<?php
// 得獎紀錄、銘柄補充、酒款評分、專欄的編輯畫面（由 index.php 登入後載入）
declare(strict_types=1);
if (!function_exists('h')) { http_response_code(404); exit; }

// 欄位：[資料庫欄位, 標籤, 型別, 必填, 其他]。選項與規則沿用原本的後台
const HTTPS_RE = '#^https://\S+$#';
function entities(): array {
  return [
    'awards' => ['title' => '得獎紀錄', 'key' => 'id', 'order' => 'year DESC, seq', 'name' => ['year', 'competition', 'award', 'brand'], 'fields' => [
      ['year', '年份', 'int', true, [1900, 2100]], ['competition', '賽事', 'select', true, ['IWC', '全國新酒鑑評會', 'Kura Master', '全米日本酒歓評会', '其他']], ['award', '獎項', 'text', true, 200], ['brand', '銘柄（日文原名）', 'text', true, 200], ['brand_zh', '銘柄（繁體）', 'text', false, 200],
      ['brewery', '酒造（日文原名）', 'text', false, 200], ['brewery_zh', '酒造（繁體）', 'text', false, 200], ['prefecture', '都道府縣（日文，例：山形県）', 'text', false, 50], ['brand_id', '對應銘柄（選填，輸入名稱搜尋）', 'brand', false, null], ['product', '商品名', 'text', false, 300], ['category', '類別', 'text', false, 200],
      ['source', '來源網址（https://）', 'url', true, 500], ['note', '備註（會以紅字顯示）', 'text', false, 1000]]],
    'brand_extras' => ['title' => '銘柄補充', 'key' => 'brand_id', 'order' => 'seq', 'name' => ['brand_id', 'tw_price', 'tw_avail'], 'fields' => [
      ['brand_id', '銘柄（輸入中文或日文名稱，點選後自動填入編號）', 'brand', true, null], ['image', '酒標圖片網址（上傳後自動填入，也可自己貼 https:// 網址）', 'img', false, 500], ['image_credit', '圖片來源／授權', 'text', false, 300], ['description', '人工介紹', 'area', false, 60000], ['source', '介紹來源網址（https://）', 'url', false, 500],
      ['tw_price', '台灣參考價格帶（例 NT$1,500–2,500）', 'text', false, 100], ['tw_avail', '台灣入手難度', 'select', false, ['常見', '專賣店', '需預訂', '台灣少見']]]],
    'sakes' => ['title' => '酒款', 'key' => 'id', 'order' => 'seq', 'name' => ['id', 'name', 'score'], 'fields' => [
      ['id', '酒款編號（存檔時自動產生：銘柄 6 位＋流水號 3 位，例 003338-001；會變成網址 /sake/編號/，之後不能改）', 'sakeid', false, null], ['brand_id', '所屬銘柄（輸入中文或日文名稱，點選後自動填入編號）', 'brand', true, null], ['name', '酒款名', 'text', true, 200], ['name_ja', '酒款名（日文原文，選填；網站顯示在中文名下方）', 'text', false, 200],
      ['jan', 'JAN 條碼（選填：酒瓶背面條碼下方的 8 或 13 位數字，同一支酒不同容量填一個即可）', 'jan', false, 30], ['grade', '特定名稱', 'select', false, ['純米大吟釀', '大吟釀', '純米吟釀', '吟釀', '特別純米', '純米', '特別本釀造', '本釀造', '普通酒', '其他']],
      ['polish', '精米步合（%）', 'int', false, [1, 100]], ['abv', '酒精度（%，例 15 或 15-16）', 'abv', false, 10], ['ml', '容量（ml，例 720）', 'int', false, [50, 20000]], ['rice', '使用米（例 山田錦）', 'text', false, 100],
      ['smv', '日本酒度（例 +3、-1.5）', 'smv', false, 10], ['acidity', '酸度（例 1.4）', 'acid', false, 10], ['yeast', '酵母（例 協会 9 號）', 'text', false, 100],
      ['summary', '簡易描述（一到兩句，酒款卡與酒款頁共用；資料不夠就留白）', 'text', false, 300],
      ['comment', '毛哥評論（一到兩句、毛哥第一人稱；沒喝過的只寫毛哥怎麼看）', 'text', false, 300], ['comment_on', '顯示毛哥評論（有寫評論才打開；關掉時酒款頁完全不出現這一區。另外要在「網站設定」打開毛哥評論總開關才會上線）', 'bool', false, null],
      ['score', '毛哥評分（0–100，沒喝過就留白）', 'int', false, [0, 100]], ['tasted_on', '品飲日期（例 2026-12-24）', 'date', false, 10], ['price', '參考價格（只存在後台，網站不顯示）', 'text', false, 100], ['featured', '代表酒款', 'bool', false, null], ['notes', '品飲筆記（長篇，選填）', 'area', false, 60000],
      ['image', '酒款照片網址（上傳後自動填入，也可自己貼 https:// 網址）', 'img', false, 500], ['video', '影片連結（https://）', 'url', false, 500]]],
  ];
}
function area(string $k, int $max): string { return str_replace("\r\n", "\n", post($k, $max)); }
function audit_any(PDO $db, string $me, string $action, string $target, $before, $after): void {
  $j = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
  $db->prepare('INSERT INTO audit_log (username, action, target, before_json, after_json) VALUES (?,?,?,?,?)')->execute([$me, $action, mb_substr($target, 0, 100, 'UTF-8'), $before === null ? null : json_encode($before, $j), $after === null ? null : json_encode($after, $j)]);
}
function brand_exists(PDO $db, int $id): bool { $q = $db->prepare('SELECT 1 FROM brands WHERE id = ? AND seq IS NOT NULL'); $q->execute([$id]); return (bool)$q->fetchColumn(); }
function img_ok(string $v): bool { return $v === '' || preg_match(HTTPS_RE, $v) || (preg_match('#^data/uploads/[^?\#"\'<>\\\\]+$#u', $v) && strpos($v, '..') === false); }
// ---- 圖片上傳：檢查後重新壓成 JPG（去掉拍攝地點等資訊），存到網站的 uploads/，欄位填完整網址 ----
const UPLOAD_URL = 'https://www.sakego.com.tw/uploads/';
function upload_max(): int { // 自訂 5 MB；主機設定更小時以主機為準
  $m = 5 * 1048576;
  foreach (['upload_max_filesize', 'post_max_size'] as $k) { $v = trim((string)ini_get($k)); $n = (int)$v * (['K' => 1024, 'M' => 1048576, 'G' => 1073741824][strtoupper(substr($v, -1))] ?? 1); if ($n > 0) $m = min($m, $n); }
  return $m;
}
function mb_text(int $n): string { return rtrim(rtrim(number_format($n / 1048576, 1), '0'), '.') . ' MB'; }
function upload_image(string $k): ?string { // 沒有選檔案回 null
  $f = $_FILES[$k] ?? null; if (!is_array($f) || !is_int($f['error'] ?? null) || $f['error'] === UPLOAD_ERR_NO_FILE) return null;
  if (in_array($f['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) || $f['size'] > upload_max()) throw new DomainException('圖片太大，上限 ' . mb_text(upload_max()));
  if ($f['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) throw new DomainException('圖片沒有上傳成功，請再試一次');
  if (!function_exists('imagecreatefromstring')) throw new DomainException('主機沒有開啟圖片處理功能（gd）');
  $i = @getimagesize($f['tmp_name']);
  if (!$i || !in_array($i[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) throw new DomainException('圖片只接受 JPG、PNG、WebP');
  if ($i[0] < 1 || $i[1] < 1 || $i[0] * $i[1] > 25000000) throw new DomainException('圖片尺寸太大，請先縮小到 2500 萬畫素以內');
  @ini_set('memory_limit', '384M');
  $src = @imagecreatefromstring((string)file_get_contents($f['tmp_name'])); if (!$src) throw new DomainException('圖片讀不出來，可能已損壞');
  $r = min(1, 1600 / max($i[0], $i[1])); $w = max(1, (int)round($i[0] * $r)); $h = max(1, (int)round($i[1] * $r));
  $im = imagecreatetruecolor($w, $h); imagefill($im, 0, 0, (int)imagecolorallocate($im, 255, 255, 255));
  imagecopyresampled($im, $src, 0, 0, 0, 0, $w, $h, $i[0], $i[1]); unset($src);
  if ($i[2] === IMAGETYPE_JPEG && function_exists('exif_read_data')) { // 手機直拍的照片轉正
    $x = @exif_read_data($f['tmp_name']); $deg = [3 => 180, 6 => 270, 8 => 90][(int)($x['Orientation'] ?? 0)] ?? 0;
    if ($deg) { $im2 = imagerotate($im, $deg, 0); if ($im2) $im = $im2; }
  }
  return upload_write($im);
}
// 把 GD 圖片存成 uploads/ 裡的 JPG，回傳完整網址（後台上傳、酒友照片通過審核共用）
function upload_write($im): string {
  $dir = dirname(__DIR__) . '/uploads'; if (!is_dir($dir) && !@mkdir($dir, 0755)) throw new DomainException('無法建立 uploads 資料夾');
  if (!is_file($dir . '/.htaccess') && @file_put_contents($dir . '/.htaccess', "# 只放圖片，其他檔案一律不能開啟\n<IfModule mod_authz_core.c>\n  Require all denied\n  <FilesMatch \"^[0-9a-f-]+\\.jpg$\">\n    Require all granted\n  </FilesMatch>\n</IfModule>\n") === false) throw new DomainException('uploads 資料夾無法寫入');
  $name = gmdate('Ym') . '-' . bin2hex(random_bytes(8)) . '.jpg';
  if (!@imagejpeg($im, $dir . '/' . $name, 85)) { @unlink($dir . '/' . $name); throw new DomainException('圖片沒有存成功，請確認主機空間'); }
  @chmod($dir . '/' . $name, 0644);
  return UPLOAD_URL . $name;
}
function upload_html(string $c, string $v): string {
  return ($v !== '' && img_ok($v) ? '<img class="pv" src="' . h(preg_match(HTTPS_RE, $v) ? $v : '/' . $v) . '" alt="目前的圖片">' : '')
    . '<label>上傳圖片（JPG、PNG、WebP，上限 ' . mb_text(upload_max()) . '；儲存後會取代上面的網址）<input type="file" name="' . h($c) . '_file" accept="image/jpeg,image/png,image/webp" data-max="' . upload_max() . '"></label>';
}
// 讀表單並檢查；失敗丟 DomainException
function read_fields(PDO $db, array $fields): array {
  $o = [];
  foreach ($fields as [$c, $label, $type, $req, $x]) {
    $label = preg_replace('/（.*$/u', '', $label);
    if ($type === 'bool') { $o[$c] = isset($_POST[$c]) ? 1 : 0; continue; }
    if ($type === 'sakeid') continue; // 存檔時由 next_sake_id() 產生
    $v = $type === 'area' ? area($c, $x) : post($c, is_int($x) ? $x : 500);
    if ($v === '') { if ($req) throw new DomainException("「{$label}」不能空白"); $o[$c] = in_array($type, ['int', 'brand'], true) ? null : ''; continue; }
    if ($type === 'int' || $type === 'brand') {
      if (!preg_match('/^\d{1,9}$/', $v)) throw new DomainException("「{$label}」請填整數");
      $v = (int)$v;
      if ($type === 'int' && ($v < $x[0] || $v > $x[1])) throw new DomainException("「{$label}」要在 {$x[0]}～{$x[1]} 之間");
      if ($type === 'brand' && !brand_exists($db, $v)) throw new DomainException("銘柄編號 {$v} 不存在");
    }
    if ($type === 'select' && !in_array($v, $x, true)) throw new DomainException("「{$label}」選項不正確");
    if ($type === 'url' && !preg_match(HTTPS_RE, $v)) throw new DomainException("「{$label}」請填 https:// 開頭的網址");
    if ($type === 'img' && !img_ok($v)) throw new DomainException("「{$label}」請填 https:// 網址或 data/uploads/檔名");
    if ($type === 'jan') { $v = (string)preg_replace('/[\s-]/', '', $v); if (!jan_ok($v)) throw new DomainException("「{$label}」要是 8、12 或 13 位數字，且最後一碼檢查碼要正確（請再對一次酒瓶上的數字）"); }
    if ($type === 'date' && !preg_match('/^\d{4}(-\d{2}){0,2}$/', $v)) throw new DomainException("「{$label}」格式例：2026-12-24");
    if ($type === 'smv') { $v = str_replace(['＋', '－', '−', ' '], ['+', '-', '-', ''], $v); if (!preg_match('/^[+-]?\d{1,2}(\.\d)?$/', $v)) throw new DomainException("「{$label}」請填數字，例 +3 或 -1.5"); if ((float)$v > 0 && $v[0] !== '+') $v = '+' . $v; }
    if ($type === 'acid' && !preg_match('/^\d(\.\d{1,2})?$/', $v)) throw new DomainException("「{$label}」請填數字，例 1.4");
    if ($type === 'abv') { $v = str_replace(['～', '~', '–', '%', ' '], ['-', '-', '-', '', ''], $v); if (!preg_match('/^\d{1,2}(\.\d)?(-\d{1,2}(\.\d)?)?$/', $v)) throw new DomainException("「{$label}」請填數字，例 15 或 15-16"); }
    $o[$c] = $v;
  }
  return $o;
}
function field_html(array $f, $v, bool $lock = false): string {
  [$c, $label, $type, $req, $x] = $f; $a = ' name="' . h($c) . '"' . ($req ? ' required' : '') . ($lock ? ' readonly' : '');
  if ($type === 'bool') return '<label class="c"><input type="checkbox" name="' . h($c) . '"' . ($v ? ' checked' : '') . '> ' . h($label) . '</label>';
  if ($type === 'sakeid') return '<label>' . h($label) . '<input readonly value="' . h($v) . '" placeholder="儲存後自動產生"></label>';
  if ($type === 'area') return '<label>' . h($label) . '<textarea rows="8"' . $a . ">\n" . h($v) . '</textarea></label>';
  if ($type === 'select') { $o = $req ? '' : '<option value="">（不填）</option>'; foreach ($x as $y) $o .= '<option' . ($y === $v ? ' selected' : '') . '>' . h($y) . '</option>'; return '<label>' . h($label) . '<select' . $a . '>' . $o . '</select></label>'; }
  return '<label>' . h($label) . '<input' . ($type === 'int' || $type === 'brand' || $type === 'jan' ? ' inputmode="numeric"' : '') . ($type === 'brand' ? ' data-brand="one"' : '') . $a . ' value="' . h($v) . '"></label>' . ($type === 'img' ? upload_html($c, (string)$v) : '');
}
function del_form(string $csrf, string $do, string $id): string {
  return '<form method="post" class="card diff">' . $csrf . '<input type="hidden" name="id" value="' . h($id) . '"><label class="c"><input type="checkbox" name="sure" required> 我確定要刪除這筆資料</label><button name="do" value="' . h($do) . '" class="no">刪除</button></form>';
}

require_once __DIR__ . '/sake-tree.php'; // 酒款三層列表、新增酒款先選銘柄、匯入酒款清單

// ---- 得獎、銘柄補充、酒款 ----
function data_page(PDO $db, string $me, string $csrf, bool $isPost): void {
  $E = entities(); $e = 'awards'; foreach (array_keys($E) as $k) if ($k === ($_GET['e'] ?? null)) $e = $k; // 資料表名稱只取自程式內的清單
  $x = $E[$e]; $key = $x['key']; $base = 'p=data&e=' . $e;
  if ($e === 'sakes') sakes_ready($db);
  // 編號：得獎是流水號、銘柄補充是銘柄編號、酒款是「003338-001」這種字串，一律當字串處理
  $kid = function ($v): string { $v = is_string($v) || is_int($v) ? (string)$v : ''; return preg_match('/^\d{1,9}(-\d{3})?$/', $v) ? $v : ''; };
  $find = function (string $id) use ($db, $e, $key): ?array { if ($id === '') return null; $q = $db->prepare("SELECT * FROM `$e` WHERE `$key` = ?"); $q->execute([$id]); return $q->fetch() ?: null; };
  if ($isPost) {
    if ($e === 'sakes' && in_array(post('do'), ['bulk_check', 'bulk_publish', 'bulk_unpublish', 'bulk_delete'], true)) sake_bulk_post($db, $me, $csrf, post('do')); // 酒款批次動作
    $id = $kid(post('id', 20)); $old = $find($id); $do = post('do');
    if ($do === 'data_save') {
      try {
        if ($id !== '' && !$old) throw new DomainException('找不到這筆資料');
        foreach ($x['fields'] as $fd) if ($fd[2] === 'img' && ($up = upload_image($fd[0] . '_file')) !== null) $_POST[$fd[0]] = $up;
        $n = read_fields($db, $x['fields']);
        if ($old && isset($n[$key]) && (string)$n[$key] !== $id) throw new DomainException('編號不能修改');
        if ($e === 'sakes' && !empty($n['comment_on']) && $n['comment'] === '') throw new DomainException('「顯示毛哥評論」打開了，但毛哥評論是空白的');
        if (!$old && $e === 'sakes') $n['id'] = next_sake_id($db, (int)$n['brand_id']);
        if (!$old && isset($n[$key]) && $find((string)$n[$key])) throw new DomainException('這個編號已經有資料了');
        $db->beginTransaction();
        $cols = []; $vals = []; foreach ($x['fields'] as $fd) if (!$old || $fd[0] !== $key) { $cols[] = $fd[0]; $vals[] = $n[$fd[0]]; } // 欄位名稱只取自 entities()
        if ($old) { $vals[] = $id; $db->prepare("UPDATE `$e` SET `" . implode('` = ?, `', $cols) . "` = ? WHERE `$key` = ?")->execute($vals); }
        else {
          $cols[] = 'seq'; $vals[] = (int)$db->query("SELECT COALESCE(MAX(seq), -1) + 1 FROM `$e`")->fetchColumn();
          $db->prepare("INSERT INTO `$e` (`" . implode('`,`', $cols) . '`) VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')')->execute($vals);
          $id = isset($n[$key]) ? (string)$n[$key] : (string)$db->lastInsertId();
        }
        if ($e === 'sakes') $db->prepare('UPDATE sakes SET edited_at = NOW() WHERE id = ?')->execute([$id]); // 最近編輯過的銘柄在列表預設展開
        audit_any($db, $me, ($old ? '修改' : '新增') . $x['title'], $e . ':' . $id, $old, $find($id)); $db->commit();
      } catch (DomainException $er) { if ($db->inTransaction()) $db->rollBack(); $GLOBALS['form_error'] = '沒有儲存：' . $er->getMessage() . '。'; }
      catch (Throwable $er) { if ($db->inTransaction()) $db->rollBack(); $GLOBALS['form_error'] = '沒有儲存：資料庫發生錯誤。'; }
      if (empty($GLOBALS['form_error'])) go($base . '&id=' . rawurlencode($id), $e === 'sakes' && !$old ? '已儲存，酒款編號 ' . $id . '。' : '已儲存。');
    } elseif ($do === 'sake_approve' && $e === 'sakes' && $old && ($old['status'] ?? '') === 'pending') {
      // 拍酒標辨識自動建的草稿：覆核後才上架
      $db->beginTransaction();
      try { $db->prepare("UPDATE sakes SET status = 'live' WHERE id = ?")->execute([$id]); audit_any($db, $me, '准許上架酒款', 'sakes:' . $id, $old, $find($id)); $db->commit(); }
      catch (Throwable $er) { $db->rollBack(); go($base . '&id=' . rawurlencode($id), '沒有上架：資料庫發生錯誤。'); }
      go($base . '&id=' . rawurlencode($id), '已准許上架，網站' . site_eta() . '自動更新。');
    } elseif ($do === 'data_delete' && $old && isset($_POST['sure'])) {
      $db->beginTransaction();
      try { $db->prepare("DELETE FROM `$e` WHERE `$key` = ?")->execute([$id]); audit_any($db, $me, '刪除' . $x['title'], $e . ':' . $id, $old, null); $db->commit(); }
      catch (Throwable $er) { $db->rollBack(); go($base, '沒有刪除：資料庫發生錯誤。'); }
      go($base, '已刪除，原內容保留在操作紀錄。');
    } else go($base, '沒有這個動作。');
  }
  $tabs = '<div class="tabs">'; foreach ($E as $k => $v) $tabs .= '<a href="?p=data&amp;e=' . $k . '"' . ($k === $e ? ' class="on"' : '') . '>' . h($v['title']) . ' ' . (int)$db->query("SELECT COUNT(*) FROM `$k`")->fetchColumn() . '</a>'; $tabs .= '</div>';
  if ($e === 'sakes' && ($_GET['id'] ?? null) === 'new' && !$isPost && (int)($_GET['brand'] ?? 0) <= 0) sake_new_pick($db, $tabs); // 新增酒款：先選地區、銘柄
  if (isset($_GET['id'])) {
    $new = $_GET['id'] === 'new'; $r = $new ? [] : $find($kid($_GET['id'])); if ($r === null) fail('找不到這筆資料。', 404);
    $err = $GLOBALS['form_error'] ?? ''; $b = $tabs . '<p><a href="?p=data&amp;e=' . $e . '">← 回列表</a></p>' . ($err ? '<p class="msg bad">' . h($err) . '</p>' : '') . '<form method="post" enctype="multipart/form-data" class="card">' . $csrf . '<input type="hidden" name="id" value="' . ($new ? '' : h((string)$r[$key])) . '">';
    if ($e === 'sakes' && $new && !$err && ($nb = (int)($_GET['brand'] ?? 0)) > 0) { $r['brand_id'] = $nb; $b .= sake_brand_head($db, $nb); } // 新增酒款：帶入剛選的銘柄
    foreach ($x['fields'] as $f) { $v = $err ? ($f[2] === 'bool' ? isset($_POST[$f[0]]) : post($f[0], 60000)) : ($r[$f[0]] ?? ''); $b .= field_html($f, $v, !$new && $f[0] === $key); }
    $pend = $e === 'sakes' && !$new && ($r['status'] ?? '') === 'pending';
    if ($e === 'sakes' && !$new && ($r['source'] ?? '') === 'musubi') $b = str_replace('<form method="post" enctype="multipart/form-data" class="card">', '<p class="msg">這支的規格來自酒結び石川縣開放資料（編號 ' . h((string)$r['source_id']) . '，CC BY 4.0），網站會標示出處。可以直接修改；重新匯入不會蓋掉你改的內容。</p><form method="post" enctype="multipart/form-data" class="card">', $b);
    $who3 = ''; if ($e === 'sakes' && !$new) { $q3 = $db->prepare('SELECT w.zh wz, b.zh bz FROM brands b JOIN breweries w ON w.id = b.brewery_id WHERE b.id = ?'); $q3->execute([(int)$r['brand_id']]); $w3 = $q3->fetch(); if ($w3) $who3 = '<p class="big"><b>' . h($w3['wz']) . '｜' . h($w3['bz']) . '｜' . h((string)$r['name']) . '</b>（酒造｜銘柄｜商品名）</p>'; }
    if ($pend) $b = str_replace('<form method="post" enctype="multipart/form-data" class="card">', '<div class="card warn"><h2>待覆核：拍酒標辨識自動建立的草稿</h2>' . $who3 . '<p>網友拍到這支酒款、杉玉錄還沒收錄，系統依 AI 讀到的酒標自動建立（被拍到 ' . (int)($r['seen'] ?? 0) . ' 次）。<b>還沒上架</b>，網站與 API 都看不到。請對照酒標核對銘柄和酒款名，補上規格後先按「儲存」，再按「准許上架」；不是正確的酒款就直接刪除。</p>'
      . '<form method="post">' . $csrf . '<input type="hidden" name="id" value="' . h((string)$r[$key]) . '"><button name="do" value="sake_approve" class="ok">准許上架</button></form></div><form method="post" enctype="multipart/form-data" class="card">', $b);
    page($x['title'] . ($new ? '：新增' : ($pend ? '：待覆核' : '')), $b . '<button name="do" value="data_save" class="ok">儲存</button></form>' . ($new ? '' : del_form($csrf, 'data_delete', (string)$r[$key])));
  }
  if ($e === 'sakes') sakes_tree_page($db, $tabs, $csrf); // 酒款：地區 → 銘柄 → 酒款 三層
  $b = $tabs . '<p><a href="?p=data&amp;e=' . $e . '&amp;id=new">＋ 新增</a></p>';
  if ($e === 'sakes') { $np = (int)$db->query("SELECT COUNT(*) FROM sakes WHERE status = 'pending'")->fetchColumn(); if ($np) $b .= '<p class="msg">有 ' . $np . ' 支拍酒標辨識自動建立的酒款等你覆核（列在最上面，覆核後才會上架）。</p>'; $b .= '<p><a href="/manage/?p=labellog">看拍酒標紀錄 →</a>　<a href="/manage/?p=musubi">匯入酒結び開放資料 →</a></p>'; }
  $b .= '<table>';
  $ord = $e === 'sakes' ? "(status = 'pending') DESC, seen DESC, seq" : $x['order']; // 待覆核的排最上面，被拍越多次越前面
  // 酒款列表：「酒造｜銘柄｜商品名」三段併列，覆核時一眼看出是哪一家的哪一支
  $sq = $e === 'sakes' ? "SELECT s.*, w.zh wz, b.zh bz FROM sakes s LEFT JOIN brands b ON b.id = s.brand_id LEFT JOIN breweries w ON w.id = b.brewery_id ORDER BY (s.status = 'pending') DESC, s.seen DESC, s.seq" : "SELECT * FROM `$e` ORDER BY " . $ord;
  if ($e === 'sakes') $x['name'] = ['id', 'wz', 'bz', 'name'];
  foreach ($db->query($sq) as $r) $b .= '<tr><td>' . (($r['status'] ?? '') === 'pending' ? '<span class="badge">待覆核・被拍 ' . (int)$r['seen'] . ' 次</span> ' : '') . '<a href="?p=data&amp;e=' . $e . '&amp;id=' . h(rawurlencode((string)$r[$key])) . '">' . h(implode('｜', array_filter(array_map(function ($c) use ($r) { return (string)$r[$c]; }, $x['name']), 'strlen'))) . '</a></tr>';
  page($x['title'], $b . '</table>');
}

// ---- 專欄 ----
const GUIDE_COLS = ['title', 'slug', 'category', 'status', 'publish_at', 'date_text', 'updated_text', 'summary', 'cover', 'cover_alt', 'body', 'ranking', 'seo_title', 'seo_description', 'author'];
function guide_page(PDO $db, string $me, string $csrf, bool $isPost): void {
  $CAT = ['guide' => '指南', 'opinion' => '毛哥觀點', 'episode' => '集數延伸'];
  $list = function (string $t, string $c, string $id) use ($db): array { $q = $db->prepare("SELECT $c FROM $t WHERE guide_id = ? ORDER BY pos"); $q->execute([$id]); return $q->fetchAll(); };
  $full = function (string $id) use ($db, $list): ?array {
    $q = $db->prepare('SELECT * FROM guides WHERE id = ?'); $q->execute([$id]); $g = $q->fetch(); if (!$g) return null;
    return $g + ['faq' => $list('guide_faqs', 'q, a', $id), 'brands' => implode(',', array_column($list('guide_brands', 'brand_id', $id), 'brand_id')), 'related' => implode(',', array_column($list('guide_related', 'related_id', $id), 'related_id'))];
  };
  $err = '';
  if ($isPost) {
    $id = post('id', 64); $old = $id !== '' ? $full($id) : null; $do = post('do');
    if ($id !== '' && !$old) go('p=guide', '找不到這篇文章。');
    if ($do === 'guide_save') {
      try {
        $dt = function (string $k, string $label): string { $v = post($k, 30); if ($v !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}(T\d{2}:\d{2}(:\d{2})?)?$/', $v)) throw new DomainException($label . '格式不正確'); return $v; };
        if (($up = upload_image('cover_file')) !== null) $_POST['cover'] = $up;
        $n = ['title' => post('title', 300), 'slug' => post('slug', 100), 'category' => post('category', 20), 'status' => post('status', 20), 'publish_at' => $dt('publish_at', '排程時間'), 'date_text' => $dt('date_text', '發布日期'), 'updated_text' => $dt('updated_text', '更新日'),
          'summary' => area('summary', 2000), 'cover' => post('cover', 500), 'cover_alt' => post('cover_alt', 500), 'body' => str_replace("\r\n", "\n", is_string($_POST['body'] ?? null) && mb_check_encoding($_POST['body'], 'UTF-8') ? $_POST['body'] : ''), 'ranking' => isset($_POST['ranking']) ? 1 : 0, 'seo_title' => post('seo_title', 300), 'seo_description' => area('seo_description', 1000), 'author' => post('author', 100)];
        if ($n['title'] === '') throw new DomainException('標題不能空白');
        if (!preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $n['slug']) || in_array($n['slug'], ['category', 'preview', 'page', 'feed'], true)) throw new DomainException('網址只能用英文小寫、數字與連字號');
        if (!isset($CAT[$n['category']]) || !in_array($n['status'], ['draft', 'published'], true)) throw new DomainException('分類或狀態不正確');
        if (!img_ok($n['cover'])) throw new DomainException('封面圖請填 https:// 網址或 data/uploads/檔名');
        if (strlen($n['body']) > 1000000) throw new DomainException('內文太長');
        if ($n['status'] === 'published' && (trim($n['body']) === '' || trim($n['summary']) === '')) throw new DomainException('發布前要有摘要和內文');
        $q = $db->prepare('SELECT 1 FROM guides WHERE slug = ? AND id <> ?'); $q->execute([$n['slug'], $id]); if ($q->fetchColumn()) throw new DomainException('這個網址已被另一篇文章使用');
        $now = gmdate('Y-m-d\TH:i', time() + 8 * 3600);
        if ($n['date_text'] === '') $n['date_text'] = $now;
        // 原本用 GitHub 的修改日期；改由後台記錄。沒有手動改更新日時，自動填現在
        if ($n['updated_text'] === '' || ($old && $n['updated_text'] === $old['updated_text'])) $n['updated_text'] = $now;
        $bs = array_values(array_unique(array_map('intval', array_filter(preg_split('/[,，、\s]+/u', post('brands', 1000)) ?: [], 'strlen'))));
        foreach ($bs as $b) if (!brand_exists($db, $b)) throw new DomainException("銘柄編號 {$b} 不存在");
        $rel = array_values(array_unique(array_filter(preg_split('/[,，、\s]+/u', post('related', 1000)) ?: [], 'strlen')));
        foreach ($rel as $r) { $q = $db->prepare('SELECT 1 FROM guides WHERE id = ? AND id <> ?'); $q->execute([$r, $id]); if (!$q->fetchColumn()) throw new DomainException("延伸閱讀編號 {$r} 不存在"); }
        $fq = []; $Q = (array)($_POST['fq'] ?? []); $A = (array)($_POST['fa'] ?? []);
        foreach ($Q as $i => $v) { $v = is_string($v) ? mb_substr(trim($v), 0, 500, 'UTF-8') : ''; $a = is_string($A[$i] ?? null) ? str_replace("\r\n", "\n", trim($A[$i])) : ''; if (($v === '') !== ($a === '')) throw new DomainException('常見問題的問題和答案都要填'); if ($v !== '') $fq[] = [$v, mb_substr($a, 0, 10000, 'UTF-8')]; }
        $db->beginTransaction();
        $vals = []; foreach (GUIDE_COLS as $c) $vals[] = $n[$c];
        if ($old) { $vals[] = $id; $db->prepare('UPDATE guides SET ' . implode(' = ?, ', GUIDE_COLS) . ' = ? WHERE id = ?')->execute($vals); }
        else { $id = bin2hex(random_bytes(6)); $db->prepare('INSERT INTO guides (' . implode(',', GUIDE_COLS) . ', id) VALUES (' . str_repeat('?,', count(GUIDE_COLS)) . '?)')->execute(array_merge($vals, [$id])); }
        foreach (['guide_faqs', 'guide_brands', 'guide_related'] as $t) $db->prepare("DELETE FROM $t WHERE guide_id = ?")->execute([$id]);
        foreach ($fq as $i => $f) $db->prepare('INSERT INTO guide_faqs (guide_id, pos, q, a) VALUES (?,?,?,?)')->execute([$id, $i, $f[0], $f[1]]);
        foreach ($bs as $i => $b) $db->prepare('INSERT INTO guide_brands (guide_id, pos, brand_id) VALUES (?,?,?)')->execute([$id, $i, $b]);
        foreach ($rel as $i => $r) $db->prepare('INSERT INTO guide_related (guide_id, pos, related_id) VALUES (?,?,?)')->execute([$id, $i, $r]);
        // 已發布的文章改網址：記下舊網址，建置時自動 301 轉址
        if ($old && $old['status'] === 'published' && $old['slug'] !== $n['slug']) $db->prepare('INSERT INTO guide_slug_history (old_slug, guide_id) VALUES (?,?) ON DUPLICATE KEY UPDATE guide_id = ?')->execute([$old['slug'], $id, $id]);
        $db->prepare('DELETE FROM guide_slug_history WHERE old_slug = ?')->execute([$n['slug']]);
        audit_any($db, $me, ($old ? '修改' : '新增') . '專欄', 'guide:' . $id, $old, $full($id)); $db->commit();
      } catch (DomainException $e) { if ($db->inTransaction()) $db->rollBack(); $err = '沒有儲存：' . $e->getMessage() . '。'; }
      catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); $err = '沒有儲存：資料庫發生錯誤。'; }
      if ($err === '') go('p=guide&id=' . $id, '已儲存。');
    } elseif ($do === 'guide_delete' && $old && isset($_POST['sure'])) {
      if ($old['status'] === 'published') go('p=guide&id=' . $id, '已發布的文章請先改成草稿並儲存，再刪除。');
      $db->beginTransaction();
      try { $db->prepare('DELETE FROM guides WHERE id = ?')->execute([$id]); audit_any($db, $me, '刪除專欄', 'guide:' . $id, $old, null); $db->commit(); } catch (Throwable $e) { $db->rollBack(); go('p=guide', '沒有刪除：資料庫發生錯誤。'); }
      go('p=guide', '已刪除，原內容保留在操作紀錄。');
    } else go('p=guide', '沒有這個動作。');
  }
  if (isset($_GET['id'])) {
    $new = $_GET['id'] === 'new'; $g = $new ? ['id' => '', 'title' => '', 'slug' => '', 'category' => 'guide', 'status' => 'draft', 'publish_at' => '', 'date_text' => '', 'updated_text' => '', 'summary' => '', 'cover' => '', 'cover_alt' => '', 'body' => '', 'ranking' => 0, 'seo_title' => '', 'seo_description' => '', 'author' => '毛哥', 'faq' => [], 'brands' => '', 'related' => ''] : $full((string)$_GET['id']);
    if (!$g) fail('找不到這篇文章。', 404);
    if ($err !== '') { // 檢查沒過：保留剛才輸入的內容
      foreach (['title', 'slug', 'category', 'status', 'publish_at', 'date_text', 'updated_text', 'summary', 'cover', 'cover_alt', 'seo_title', 'seo_description', 'author', 'brands', 'related'] as $k) $g[$k] = post($k, 10000);
      $g['body'] = is_string($_POST['body'] ?? null) ? $_POST['body'] : ''; $g['ranking'] = isset($_POST['ranking']); $g['faq'] = []; foreach ((array)($_POST['fq'] ?? []) as $i => $v) if (is_string($v) && ($v !== '' || !empty($_POST['fa'][$i]))) $g['faq'][] = ['q' => $v, 'a' => (string)($_POST['fa'][$i] ?? '')];
    }
    $in = function (string $k, string $label, string $type = 'text', string $more = '') use ($g): string { return '<label>' . h($label) . '<input type="' . $type . '" name="' . $k . '" value="' . h($g[$k]) . '" ' . $more . '></label>'; };
    $ta = function (string $k, string $label, int $rows) use ($g): string { return '<label>' . h($label) . '<textarea name="' . $k . '" rows="' . $rows . "\">\n" . h($g[$k]) . '</textarea></label>'; };
    $cat = ''; foreach ($CAT as $k => $v) $cat .= '<option value="' . $k . '"' . ($k === $g['category'] ? ' selected' : '') . '>' . $v . '</option>';
    $b = '<p><a href="?p=guide">← 回列表</a></p>' . ($err !== '' ? '<p class="msg bad">' . h($err) . '</p>' : '') . '<form method="post" enctype="multipart/form-data" class="card wide">' . $csrf . '<input type="hidden" name="id" value="' . h($g['id']) . '">' . $in('title', '標題', 'text', 'required') . $in('slug', '網址（英文小寫、數字與連字號；發布後修改會自動轉址）', 'text', 'required')
      . '<label>分類<select name="category">' . $cat . '</select></label><label>狀態<select name="status"><option value="draft">草稿</option><option value="published"' . ($g['status'] === 'published' ? ' selected' : '') . '>發布</option></select></label>'
      . $in('publish_at', '排程發布時間（選填，台灣時間）', 'datetime-local') . $in('date_text', '發布日期（空白＝現在）', 'datetime-local') . $in('updated_text', '最後更新日（沒有改這格，儲存時自動填現在）', 'datetime-local')
      . $ta('summary', '摘要（80–120 字）', 4) . $in('cover', '封面圖網址（上傳後自動填入，也可自己貼 https:// 網址）') . upload_html('cover', (string)$g['cover']) . $in('cover_alt', '封面圖說明') . $ta('body', '內文（Markdown；[[十四代]] 連到銘柄，單獨一行 [[榜單]] 產生榜單）', 24) . '<h2>常見問題</h2>';
    foreach (array_merge($g['faq'], [['q' => '', 'a' => ''], ['q' => '', 'a' => '']]) as $f) $b .= '<label>問題<input name="fq[]" value="' . h($f['q']) . '"></label><label>答案<textarea name="fa[]" rows="3">' . "\n" . h($f['a']) . '</textarea></label>';
    $b .= $in('brands', '關聯銘柄（輸入名稱搜尋加入；編號用逗號分開，依榜單順序）', 'text', 'data-brand="many"') . '<label class="c"><input type="checkbox" name="ranking"' . ($g['ranking'] ? ' checked' : '') . '> 榜單型文章</label>' . $in('related', '延伸閱讀的文章編號（選填，逗號分開）') . $in('seo_title', 'SEO 標題（選填）') . $ta('seo_description', 'SEO 描述（選填）', 2) . $in('author', '作者') . '<button name="do" value="guide_save" class="ok">儲存</button></form>' . ($new ? '' : del_form($csrf, 'guide_delete', $g['id']));
    page($new ? '新增文章' : '編輯文章', $b);
  }
  $b = '<p><a href="?p=guide&amp;id=new">＋ 新增文章</a></p><table><tr><th>標題<th>狀態<th>網址<th>編號</tr>';
  foreach ($db->query('SELECT id, title, status, slug FROM guides ORDER BY date_text DESC') as $r) $b .= '<tr><td><a href="?p=guide&amp;id=' . h($r['id']) . '">' . h($r['title']) . '</a><td>' . ($r['status'] === 'published' ? '發布' : '草稿') . '<td>' . h($r['slug']) . '<td>' . h($r['id']) . '</tr>';
  page('專欄', $b . '</table>');
}

// ---- 網站設定：社群、LINE、GA。存成一筆 JSON，格式和 data/site.json 相同 ----
const SOCIALS = ['facebook' => 'Facebook 粉絲專頁', 'instagram' => 'Instagram', 'youtube' => 'YouTube', 'tiktok' => 'TikTok', 'threads' => 'Threads'];
// 還沒存過時，帶入網站現在的內容
function setting_raw(PDO $db, string $k): string {
  require_once dirname(__DIR__) . '/inc/export.php'; $db->exec(SETTINGS_SQL);
  $q = $db->prepare('SELECT v FROM settings WHERE k = ?'); $q->execute([$k]); $v = $q->fetchColumn();
  return is_string($v) ? $v : (string)@file_get_contents(dirname(__DIR__) . '/data/' . $k . '.json');
}
function setting_save(PDO $db, string $me, string $k, string $action, $before, array $after): void {
  $j = json_encode($after, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
  $db->beginTransaction();
  $db->prepare('INSERT INTO settings (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = ?')->execute([$k, $j, $j]);
  audit_any($db, $me, $action, 'settings:' . $k, $before, $after); $db->commit();
}
function site_page(PDO $db, string $me, string $csrf, bool $isPost): void {
  $cur = json_decode(setting_raw($db, 'site'), true);
  if (!is_array($cur) || !preg_match('#^https://[a-z0-9.-]+/$#', (string)($cur['siteUrl'] ?? ''))) fail('讀不到目前的網站設定，為了安全先不開放修改。', 503);
  $v = ['gaId' => (string)($cur['gaId'] ?? ''), 'adsenseId' => (string)($cur['adsenseId'] ?? ''), 'showMaogeScore' => ($cur['showMaogeScore'] ?? false) === true, 'showMaogeComment' => ($cur['showMaogeComment'] ?? false) === true, 'scanEnabled' => ($cur['scanEnabled'] ?? true) !== false, 'addFriendUrl' => (string)($cur['line']['addFriendUrl'] ?? ''), 'lineId' => (string)($cur['line']['id'] ?? ''), 'qr' => ltrim((string)($cur['line']['qrImage'] ?? ''), '/')];
  foreach (SOCIALS as $k => $l) $v[$k] = (string)($cur['social'][$k] ?? '');
  $err = '';
  if ($isPost) {
    if (post('do') === 'label_save') label_save($db, $me);
    if (post('do') !== 'site_save') go('p=site', '沒有這個動作。');
    foreach (array_merge(['gaId', 'adsenseId', 'addFriendUrl', 'lineId', 'qr'], array_keys(SOCIALS)) as $k) $v[$k] = post($k, 500);
    $v['showMaogeScore'] = isset($_POST['showMaogeScore']); $v['showMaogeComment'] = isset($_POST['showMaogeComment']); $v['scanEnabled'] = isset($_POST['scanEnabled']); $v['qr'] = ltrim($v['qr'], '/');
    try {
      foreach (SOCIALS as $k => $l) if ($v[$k] !== '' && !preg_match('#^https://[^\s"\'<>]+$#', $v[$k])) throw new DomainException("「{$l}」請填 https:// 開頭的完整網址");
      if ($v['addFriendUrl'] !== '' && !preg_match('#^https://(lin\.ee|line\.me|page\.line\.me)/[^\s"\'<>]+$#', $v['addFriendUrl'])) throw new DomainException('「加入好友連結」請填 LINE 官方的連結，例如 https://lin.ee/…');
      if ($v['lineId'] !== '' && !preg_match('/^@[A-Za-z0-9._-]{1,30}$/', $v['lineId'])) throw new DomainException('「官方帳號 ID」請填 @ 開頭的 ID');
      if ($v['gaId'] !== '' && !preg_match('/^G-[A-Z0-9]{4,15}$/', $v['gaId'])) throw new DomainException('「Google Analytics ID」格式是 G- 加英數字');
      // Google 有時顯示 ca-pub-…，兩種都接受，統一存成 pub-…
      $v['adsenseId'] = preg_replace('/^ca-/', '', $v['adsenseId']);
      if ($v['adsenseId'] !== '' && !preg_match('/^pub-[0-9]{16}$/D', $v['adsenseId'])) throw new DomainException('「AdSense 發布商 ID」格式是 pub- 加 16 個數字');
      if (($up = upload_image('qr_file')) !== null) $v['qr'] = $up;
      if (!img_ok($v['qr'])) throw new DomainException('「QR code 圖片」請填 https:// 網址或 data/uploads/檔名');
      $n = $cur; $n['gaId'] = $v['gaId']; $n['adsenseId'] = $v['adsenseId']; $n['showMaogeScore'] = $v['showMaogeScore']; $n['showMaogeComment'] = $v['showMaogeComment']; $n['scanEnabled'] = $v['scanEnabled']; $n['social'] = [];
      foreach (SOCIALS as $k => $l) $n['social'][$k] = $v[$k];
      $n['line'] = ['addFriendUrl' => $v['addFriendUrl'], 'id' => $v['lineId'], 'qrImage' => $v['qr']];
      setting_save($db, $me, 'site', '修改網站設定', $cur, $n);
    } catch (DomainException $e) { $err = '沒有儲存：' . $e->getMessage() . '。'; }
    catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); $err = '沒有儲存：資料庫發生錯誤。'; }
    if ($err === '') go('p=site', '已儲存。網站' . site_eta() . '自動更新。');
  }
  $in = function (string $k, string $label, string $ph) use ($v): string { return '<label>' . h($label) . '<input name="' . $k . '" value="' . h($v[$k]) . '" placeholder="' . h($ph) . '" maxlength="500"></label>'; };
  $b = ($err !== '' ? '<p class="msg bad">' . h($err) . '</p>' : '') . '<form method="post" enctype="multipart/form-data" class="card">' . $csrf . '<h2>毛哥說社群</h2><p>空白的項目不會顯示在網站上。</p>';
  foreach (SOCIALS as $k => $l) $b .= $in($k, $l, 'https://');
  $b .= '<h2>LINE 官方帳號</h2>' . $in('addFriendUrl', '加入好友連結', 'https://lin.ee/…') . $in('lineId', '官方帳號 ID', '@') . $in('qr', 'QR code 圖片網址（上傳後自動填入）', 'https://') . upload_html('qr', $v['qr'])
    . '<h2>其他</h2>' . $in('gaId', 'Google Analytics ID', 'G-') . '<label class="c"><input type="checkbox" name="showMaogeScore"' . ($v['showMaogeScore'] ? ' checked' : '') . '> 顯示毛哥評分（關閉時，網站與 API 都不顯示分數，已填的分數會保留）</label>'
    . '<label class="c"><input type="checkbox" name="showMaogeComment"' . ($v['showMaogeComment'] ? ' checked' : '') . '> 顯示毛哥評論（總開關。關閉時，網站與 API 都不顯示任何酒款的毛哥評論；打開後，也只顯示各酒款自己有打開的評論；已寫的評論會保留）</label>'
    . '<label class="c"><input type="checkbox" name="scanEnabled"' . ($v['scanEnabled'] ? ' checked' : '') . '> 開放「掃條碼查酒」（關閉時，網站拿掉「查酒」選單、掃條碼頁顯示暫停中，LINE 不再提供掃條碼；已填的 JAN 條碼會保留）</label>'
    . $in('adsenseId', 'AdSense 發布商 ID（選填）', 'pub-') . '<p>填好後會產生 ads.txt，並在網頁加上 Google 的驗證標籤，用來申請 AdSense；目前不會顯示 Google 廣告。</p>'
    . '<p>正式網址：' . h($cur['siteUrl']) . '（固定，不能在這裡修改）</p><button name="do" value="site_save" class="ok">儲存</button></form>';
  page('網站設定', $b . label_form($db, $csrf));
}

// ---- 廣告：5 個版位＋刊登洽詢，格式和 data/ads.json 相同 ----
// 版位：[名稱, 說明, 可指定投放, 贊助卡片]
const AD_SLOTS = [
  'carousel' => ['首頁輪播', '建議 1600×600，重要文字放中間；依順序全部輪播', false, false],
  'railTop' => ['側欄上方', '300×250；多則時每次隨機顯示一則', true, false],
  'railBottom' => ['側欄下方', '300×600；多則時每次隨機顯示一則', true, false],
  'banner' => ['橫幅', '970×90，排名頁與得獎頁上方；多則時每次隨機顯示一則', false, false],
  'sponsors' => ['贊助卡片', '顯示在銘柄頁與酒造頁；圖片建議 600×600；多則時每次隨機顯示一則', true, true],
];
const AD_IDS = ['areaIds' => '指定縣編號（選填，看網址 /area/15/）', 'breweryIds' => '指定酒造編號（選填，看網址 /brewery/123/）', 'brandIds' => '指定銘柄（選填，輸入名稱搜尋加入）'];
function ad_state(array $a): string {
  $d = gmdate('Y-m-d', time() + 8 * 3600);
  if (($a['enabled'] ?? true) === false) return '已下架';
  if (($a['from'] ?? '') !== '' && $a['from'] > $d) return '還沒開始';
  return ($a['until'] ?? '') !== '' && $a['until'] < $d ? '已到期' : '上架中';
}
function ad_read(bool $target, bool $sponsor): array {
  $o = ['enabled' => isset($_POST['enabled'])];
  foreach (['from' => '開始日期', 'until' => '結束日期'] as $k => $l) {
    $o[$k] = post($k, 10); if ($o[$k] === '') continue;
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $o[$k], $m) || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) throw new DomainException("「{$l}」不正確");
  }
  if ($o['from'] !== '' && $o['until'] !== '' && $o['from'] > $o['until']) throw new DomainException('結束日期不能早於開始日期');
  foreach (['advertiser' => 200, 'title' => 200, 'text' => 1000, 'cta' => 50, 'href' => 1000] as $k => $m) $o[$k] = post($k, $m);
  if ($o['advertiser'] === '') throw new DomainException('「廣告主名稱」不能空白');
  if ($o['href'] !== '' && !preg_match('#^https://[^\s"\'<>]+$#', $o['href'])) throw new DomainException('「點擊連結」請填 https:// 開頭的完整網址');
  if ($sponsor && ($o['title'] === '' || $o['href'] === '')) throw new DomainException('贊助卡片的「標題」和「點擊連結」都要填');
  if ($target) foreach (AD_IDS as $k => $l) {
    $v = post($k, 1000); if (!preg_match('/^[0-9,，、\s]*$/u', $v)) throw new DomainException('指定的編號只能填數字與逗號');
    $o[$k] = implode(',', array_filter(preg_split('/[,，、\s]+/u', $v) ?: [], 'strlen'));
  }
  if ($sponsor) $o['warn'] = isset($_POST['warn']);
  if (($up = upload_image('image_file')) !== null) $_POST['image'] = $up;
  $o['image'] = ltrim(post('image', 500), '/'); if (!img_ok($o['image'])) throw new DomainException('「圖片」請填 https:// 網址或 data/uploads/檔名');
  if (!$sponsor && $o['image'] === '' && $o['title'] === '') throw new DomainException('圖片和標題至少要有一項');
  return $o;
}
function ads_page(PDO $db, string $me, string $csrf, bool $isPost): void {
  $raw = setting_raw($db, 'ads'); $cur = json_decode($raw, true); $ver = hash('sha256', $raw);
  if (!is_array($cur) || !is_array($cur['contact'] ?? null)) fail('讀不到目前的廣告資料，為了安全先不開放修改。', 503);
  foreach (array_keys(AD_SLOTS) as $k) if (!is_array($cur[$k] ?? null)) $cur[$k] = [];
  $slot = 'carousel'; foreach (array_keys(AD_SLOTS) as $k) if ($k === ($_GET['s'] ?? null)) $slot = $k;
  [$name, $hint, $target, $sponsor] = AD_SLOTS[$slot]; $list = array_values($cur[$slot]); $base = 'p=ads&s=' . $slot;
  $open = isset($_GET['i']); $new = $open && $_GET['i'] === 'new'; $i = $open && !$new ? (int)$_GET['i'] : -1;
  if ($open && !$new && !isset($list[$i])) go($base, '找不到這則廣告。');
  $csrf .= '<input type="hidden" name="ver" value="' . $ver . '">'; $err = ''; $n = $cur;
  if ($isPost) {
    $do = post('do');
    try {
      if (!hash_equals($ver, post('ver', 64))) throw new DomainException('廣告資料剛才已被修改，請重新整理頁面再試');
      if ($do === 'ad_save' && $open) {
        $a = ad_read($target, $sponsor); if (!$new) array_splice($list, $i, 1);
        $pos = min(max(1, (int)post('pos', 5)), count($list) + 1); array_splice($list, $pos - 1, 0, [$a]);
        $n[$slot] = $list; setting_save($db, $me, 'ads', ($new ? '新增' : '修改') . '廣告：' . $name, $cur, $n);
      } elseif ($do === 'ad_delete' && $i >= 0 && isset($_POST['sure'])) {
        array_splice($list, $i, 1); $n[$slot] = $list; setting_save($db, $me, 'ads', '刪除廣告：' . $name, $cur, $n);
      } elseif ($do === 'ad_contact') {
        $c = ['email' => post('email', 200), 'phone' => post('phone', 50), 'url' => post('url', 500)];
        if ($c['email'] !== '' && !filter_var($c['email'], FILTER_VALIDATE_EMAIL)) throw new DomainException('Email 格式不正確');
        if ($c['url'] !== '' && !preg_match('#^https://[^\s"\'<>]+$#', $c['url'])) throw new DomainException('「洽詢網址」請填 https:// 開頭的完整網址');
        $n['contact'] = $c; setting_save($db, $me, 'ads', '修改刊登洽詢', $cur, $n);
      } else throw new DomainException('沒有這個動作');
    } catch (DomainException $e) { $err = '沒有儲存：' . $e->getMessage() . '。'; }
    catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); $err = '沒有儲存：資料庫發生錯誤。'; }
    if ($err === '') go($base, '已儲存。網站' . site_eta() . '自動更新。');
  }
  $msg = $err !== '' ? '<p class="msg bad">' . h($err) . '</p>' : '';
  $tabs = '<div class="tabs">'; foreach (AD_SLOTS as $k => $x) $tabs .= '<a href="?p=ads&amp;s=' . $k . '"' . ($k === $slot ? ' class="on"' : '') . '>' . $x[0] . ' ' . count($cur[$k]) . '</a>'; $tabs .= '</div>';
  if ($open) {
    $list = array_values($cur[$slot]); $a = $new ? ['enabled' => true, 'warn' => true] : $list[$i];
    $v = function (string $k) use ($a, $err): string { return $err !== '' ? post($k, 1000) : (is_scalar($a[$k] ?? '') ? (string)($a[$k] ?? '') : implode(',', $a[$k])); };
    $ck = function (string $k) use ($a, $err): string { return ($err !== '' ? isset($_POST[$k]) : ($a[$k] ?? true) !== false) ? ' checked' : ''; };
    $in = function (string $k, string $l, string $type = 'text', string $more = '') use ($v): string { return '<label>' . h($l) . '<input type="' . $type . '" name="' . $k . '" value="' . h($v($k)) . '" ' . $more . '></label>'; };
    $img = ltrim($v('image'), '/'); $cnt = count($list) + ($new ? 1 : 0);
    $b = $tabs . '<p><a href="?p=ads&amp;s=' . $slot . '">← 回列表</a></p>' . $msg . '<form method="post" enctype="multipart/form-data" class="card">' . $csrf . '<p>' . h($hint) . '</p>'
      . '<label class="c"><input type="checkbox" name="enabled"' . $ck('enabled') . '> 上架（取消勾選＝下架，例如尚未付款）</label>'
      . $in('from', '開始日期（選填，這天之前不顯示）', 'date') . $in('until', '結束日期（選填，過了這天自動下架）', 'date') . $in('advertiser', '廣告主名稱', 'text', 'required')
      . '<p>酒類廣告請在圖片內放入法定警語「禁止酒駕　飲酒過量，有害健康」：警語至少佔圖片 10%，文字至少佔警語區塊一半。</p>'
      . '<label>圖片網址（上傳後自動填入，也可自己貼 https:// 網址）<input name="image" value="' . h($img) . '"></label>' . upload_html('image', $img)
      . $in('href', '點擊連結（https://）', 'url', $sponsor ? 'required' : '') . $in('title', $sponsor ? '標題（例：在○○酒舖買得到）' : '標題（沒有圖片時顯示，也是圖片的替代文字）', 'text', $sponsor ? 'required' : '') . $in('text', '說明文字（選填）') . $in('cta', '按鈕文字（選填，例：前往購買）');
    if ($target) foreach (AD_IDS as $k => $l) $b .= $in($k, $l . '，用逗號分開', 'text', $k === 'brandIds' ? 'data-brand="many"' : '');
    if ($target) $b .= '<p>三項都空白＝全站顯示。</p>';
    if ($sponsor) $b .= '<label class="c"><input type="checkbox" name="warn"' . $ck('warn') . '> 附上法定警語（酒類請保持勾選；酒器、餐廳等非酒類可取消）</label>';
    $b .= '<label>順序（1～' . $cnt . '）<input type="number" name="pos" min="1" max="' . $cnt . '" value="' . ($new ? $cnt : $i + 1) . '"></label><button name="do" value="ad_save" class="ok">儲存</button></form>';
    if (!$new) $b .= '<form method="post" class="card diff">' . $csrf . '<label class="c"><input type="checkbox" name="sure" required> 我確定要刪除這則廣告</label><button name="do" value="ad_delete" class="no">刪除</button></form>';
    page($name . ($new ? '：新增廣告' : '：修改廣告'), $b);
  }
  $b = $tabs . $msg . '<p>' . h($hint) . '</p><p><a href="?p=ads&amp;s=' . $slot . '&amp;i=new">＋ 新增廣告</a></p><table><tr><th>順序<th>廣告主<th>標題<th>期間<th>狀態</tr>';
  foreach ($list as $k => $a) $b .= '<tr><td>' . ($k + 1) . '<td><a href="?p=ads&amp;s=' . $slot . '&amp;i=' . $k . '">' . h(($a['advertiser'] ?? '') ?: '（未填）') . '</a><td>' . h($a['title'] ?? '') . '<td>' . h((($a['from'] ?? '') ?: '不限') . ' ～ ' . (($a['until'] ?? '') ?: '不限')) . '<td>' . ad_state($a) . '</tr>';
  if (!$list) $b .= '<tr><td colspan="5">這個版位目前沒有廣告</tr>';
  $c = $cur['contact']; $cv = function (string $k) use ($c, $err): string { return h($err !== '' ? post($k, 500) : ($c[$k] ?? '')); };
  page('廣告', $b . '</table><form method="post" class="card">' . $csrf . '<h2>刊登洽詢</h2><p>顯示在廣告合作、隱私權、店家等頁面。</p><label>Email<input type="email" name="email" value="' . $cv('email') . '"></label><label>電話（選填）<input name="phone" value="' . $cv('phone') . '"></label><label>洽詢網址（選填，https://）<input type="url" name="url" value="' . $cv('url') . '"></label><button name="do" value="ad_contact" class="ok">儲存洽詢方式</button></form>');
}

// ---- 店家版位方案與價格，格式和 data/shop-plans.json 相同 ----
const PLAN_TIERS = ['免費', '推薦', '精選'];
function plans_page(PDO $db, string $me, string $csrf, bool $isPost): void {
  $cur = json_decode(setting_raw($db, 'shop-plans'), true);
  if (!is_array($cur) || !is_array($cur['plans'] ?? null)) fail('讀不到目前的店家方案，為了安全先不開放修改。', 503);
  $v = ['show' => ($cur['show'] ?? false) === true, 'boostKm' => (string)($cur['boostKm'] ?? 5), 'note' => (string)($cur['note'] ?? '')]; $rows = $cur['plans']; $err = '';
  if ($isPost) {
    $v = ['show' => isset($_POST['show']), 'boostKm' => post('boostKm', 3), 'note' => post('note', 500)]; $rows = [];
    $cell = function (string $k, $i, int $max): string { $x = $_POST[$k][$i] ?? ''; return is_string($x) && mb_check_encoding($x, 'UTF-8') ? mb_substr(trim(str_replace("\r\n", "\n", $x)), 0, $max, 'UTF-8') : ''; };
    foreach (array_slice(array_keys((array)($_POST['name'] ?? [])), 0, 20) as $i) {
      $r = ['tier' => $cell('tier', $i, 10), 'name' => $cell('name', $i, 100), 'price' => $cell('price', $i, 100), 'period' => $cell('period', $i, 20), 'features' => $cell('features', $i, 3000)];
      if ($r['name'] . $r['price'] . $r['period'] . $r['features'] !== '') $rows[] = $r;
    }
    try {
      if (post('do') !== 'plans_save') throw new DomainException('沒有這個動作');
      if (!preg_match('/^\d{1,2}$/', $v['boostKm']) || (int)$v['boostKm'] > 50) throw new DomainException('優先距離請填 0～50');
      foreach ($rows as $r) {
        if ($r['name'] === '') throw new DomainException('每個方案都要填名稱；要刪除方案，請把那一格全部清空');
        if (!in_array($r['tier'], PLAN_TIERS, true)) throw new DomainException('版位等級不正確');
      }
      setting_save($db, $me, 'shop-plans', '修改店家方案', $cur, ['show' => $v['show'], 'boostKm' => (int)$v['boostKm'], 'note' => $v['note'], 'plans' => $rows]);
    } catch (DomainException $e) { $err = '沒有儲存：' . $e->getMessage() . '。'; }
    catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); $err = '沒有儲存：資料庫發生錯誤。'; }
    if ($err === '') go('p=plans', '已儲存。網站' . site_eta() . '自動更新。');
  }
  $b = ($err !== '' ? '<p class="msg bad">' . h($err) . '</p>' : '') . '<form method="post" class="card">' . $csrf
    . '<label class="c"><input type="checkbox" name="show"' . ($v['show'] ? ' checked' : '') . '> 在「廣告合作」與「店家登錄」頁顯示方案與價格</label>'
    . '<label>「找離我最近的店」時，付費店家在幾公里內優先排前面（0～50，預設 5）<input type="number" name="boostKm" min="0" max="50" required value="' . h($v['boostKm']) . '"></label>'
    . '<label>方案說明（選填，例：價格未稅，可依刊登期間優惠）<input name="note" maxlength="500" value="' . h($v['note']) . '"></label><p>要刪除方案，把那一格全部清空再儲存。最下面的空白格用來新增。</p>';
  $rows[] = ['tier' => '推薦'];
  foreach (array_values($rows) as $i => $r) {
    $o = ''; foreach (PLAN_TIERS as $x) $o .= '<option' . (($r['tier'] ?? '') === $x ? ' selected' : '') . '>' . $x . '</option>';
    $b .= '<h2>' . ($i === count($rows) - 1 ? '新增方案' : '方案 ' . ($i + 1)) . '</h2><label>版位等級<select name="tier[]">' . $o . '</select></label><label>方案名稱<input name="name[]" value="' . h($r['name'] ?? '') . '"></label>'
      . '<label>價格（例：NT$ 1,500；不填顯示「洽詢」）<input name="price[]" value="' . h($r['price'] ?? '') . '"></label><label>期間（例：月、季、年）<input name="period[]" value="' . h($r['period'] ?? '') . '"></label>'
      . '<label>方案內容（一行一項）<textarea name="features[]" rows="4">' . "\n" . h($r['features'] ?? '') . '</textarea></label>';
  }
  page('店家版位方案與價格', $b . '<button name="do" value="plans_save" class="ok">儲存</button></form>');
}

// ---- 拍酒標辨識（AI）：開關、每日張數上限、模型。存在 settings 的 label_ai（不會匯出到網站，改了立即生效）----
function label_form(PDO $db, string $csrf): string {
  require_once dirname(__DIR__) . '/inc/label.php';
  $s = label_settings($db); $r = label_ready($db); $n = label_today($db);
  $opt = ''; foreach (LABEL_MODELS as $k => $l) $opt .= '<option value="' . h($k) . '"' . ($s['model'] === $k ? ' selected' : '') . '>' . h($l) . '</option>';
  $st = $r['ok'] ? '<p class="msg">運作中：網站「掃條碼查酒」頁有「拍酒標辨識」，LINE 傳酒標照片會回覆。</p>' : '<p class="msg bad">目前沒有運作：' . h($r['why']) . '。</p>';
  return '<form method="post" class="card" id="label-ai">' . $csrf . '<h2>拍酒標辨識（AI）</h2>' . $st
    . '<p>今天已辨識 <b>' . $n . '</b> 張／每日上限 ' . $s['daily'] . ' 張。照片會送到 Anthropic 辨識，不會存在杉玉錄主機。</p>'
    . '<p><a href="/manage/?p=labellog">看拍酒標紀錄（AI 讀到什麼、有沒有對到）→</a></p>'
    . '<label class="c"><input type="checkbox" name="label_on"' . ($s['on'] ? ' checked' : '') . '> 開放拍酒標辨識（效果不好可以隨時關掉，立即生效）</label>'
    . '<label>每日張數上限（全站合計，到了就暫停到隔天；1～5000）<input name="label_daily" inputmode="numeric" value="' . $s['daily'] . '"></label>'
    . '<label>每人每日上限（以 IP 或 LINE 帳號計算；1～100）<input name="label_per" inputmode="numeric" value="' . $s['perUser'] . '"></label>'
    . '<label>辨識模型<select name="label_model">' . $opt . '</select></label>'
    . '<h3>照片提供（投稿待審）</h3><p>辨識完成後，請使用者勾選同意才會把照片送來；照片先進<a href="/manage/?p=photos">照片投稿</a>待審，通過才出現在酒款頁。沒有勾選的照片不存。關掉時辨識照常。</p>'
    . '<label class="c"><input type="checkbox" name="label_share"' . ($s['share'] ? ' checked' : '') . '> 開放「提供照片給杉玉錄使用」（首頁查酒專區的「提供照片」小字也跟著顯示）</label>'
    . '<label>每支酒款待審照片上限（到了暫停收這支的新照片；1～50）<input name="label_share_cap" inputmode="numeric" value="' . $s['shareCap'] . '"></label>'
    . '<p>費用估算：每日上限 × 每張費用，例如 Opus 每天 50 張最多約 NT$30。</p>'
    . '<p>收錄範圍：日本酒、Craft Sake、梅酒等利口酒、燒酎、泡盛。選 Opus 或 Sonnet 時，會先用 Haiku 快速判斷（每張多約 NT$0.02），很確定不在範圍內（威士忌、葡萄酒、不是酒標）就不做正式辨識；這種照片不扣使用者的每人張數，但仍算進全站每日張數。</p>'
    . '<button name="do" value="label_save" class="ok">儲存拍酒標辨識設定</button></form>';
}
function label_save(PDO $db, string $me): void {
  require_once dirname(__DIR__) . '/inc/label.php';
  $before = label_settings($db); $d = post('label_daily', 10); $p = post('label_per', 10); $m = post('label_model', 50);
  if (!preg_match('/^\d{1,4}$/', $d) || (int)$d < 1 || (int)$d > 5000) go('p=site#label-ai', '沒有儲存：每日張數上限要在 1～5000 之間。');
  if (!preg_match('/^\d{1,3}$/', $p) || (int)$p < 1 || (int)$p > 100) go('p=site#label-ai', '沒有儲存：每人每日上限要在 1～100 之間。');
  if (!isset(LABEL_MODELS[$m])) go('p=site#label-ai', '沒有儲存：模型選項不正確。');
  $c = post('label_share_cap', 10); if ($c === '') $c = (string)$before['shareCap'];
  if (!preg_match('/^\d{1,2}$/', $c) || (int)$c < 1 || (int)$c > 50) go('p=site#label-ai', '沒有儲存：每支酒款待審照片上限要在 1～50 之間。');
  $after = ['on' => isset($_POST['label_on']), 'daily' => (int)$d, 'perUser' => (int)$p, 'model' => $m, 'share' => isset($_POST['label_share']), 'shareCap' => (int)$c];
  try { setting_save($db, $me, 'label_ai', '修改拍酒標辨識設定', $before, $after); }
  catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); go('p=site#label-ai', '沒有儲存：資料庫發生錯誤。'); }
  go('p=site#label-ai', '已儲存拍酒標辨識設定，立即生效。');
}

// ---- 拍酒標紀錄：AI 讀到什麼、有沒有對到（不記是誰、不存照片，保留 90 天）----
function label_log_page(PDO $db): void {
  require_once dirname(__DIR__) . '/inc/label.php';
  $db->exec(LABEL_LOG_SQL);
  $R = ['sake' => '命中酒款', 'cands' => '列出候選讓使用者選', 'draft' => '建了待覆核草稿', 'brand' => '只到銘柄', 'brand_only' => '只讀到銘柄名（已提示再拍）', 'brewery' => '只對到同酒造', 'none' => '沒對到', 'other' => '不在收錄範圍'];
  $K = ['sake' => '日本酒', 'craft_sake' => 'Craft Sake', 'liqueur' => '梅酒・利口酒', 'shochu' => '燒酎・泡盛', 'other' => '其他'];
  $C = ['high' => '清楚', 'medium' => '部分猜測', 'low' => '看不清'];
  $sum = []; foreach ($db->query('SELECT result, COUNT(*) n FROM label_log WHERE at >= NOW() - INTERVAL 30 DAY GROUP BY result') as $r) $sum[$r['result']] = (int)$r['n'];
  $all = array_sum($sum);
  $b = '<div class="card"><h2>最近 30 天</h2><p>共 <b>' . $all . '</b> 次' . ($all ? '' : '（還沒有紀錄）') . '</p>';
  if ($all) { $b .= '<table>'; foreach ($R as $k => $l) if (!empty($sum[$k])) $b .= '<tr><td>' . h($l) . '</td><td>' . $sum[$k] . ' 次（' . round($sum[$k] * 100 / $all) . '%）</td></tr>'; $b .= '</table>'; }
  $b .= '<p>只記時間、來源（網站或 LINE）、AI 讀到的銘柄與品名、對到哪裡；不記是誰拍的、不記 IP、不存照片，保留 ' . LABEL_LOG_DAYS . ' 天。</p></div>';
  $top = $db->query("SELECT l.brand_id, b.zh, COUNT(*) n, SUM(l.result = 'sake') hit FROM label_log l JOIN brands b ON b.id = l.brand_id WHERE l.at >= NOW() - INTERVAL 30 DAY GROUP BY l.brand_id, b.zh ORDER BY n DESC LIMIT 20")->fetchAll();
  if ($top) { $b .= '<div class="card"><h2>最常被拍的銘柄（30 天）</h2><table><tr><th>銘柄</th><th>次數</th><th>命中酒款</th></tr>'; foreach ($top as $r) $b .= '<tr><td>' . h($r['zh']) . '（' . (int)$r['brand_id'] . '）</td><td>' . (int)$r['n'] . '</td><td>' . (int)$r['hit'] . '</td></tr>'; $b .= '</table><p>次數多、命中少的銘柄，代表大家常拍但杉玉錄還缺它的酒款，可以優先補。</p></div>'; }
  $b .= '<div class="card"><h2>最近 100 次</h2><table><tr><th>時間</th><th>來源</th><th>AI 讀到</th><th>結果</th></tr>';
  foreach ($db->query('SELECT l.*, b.zh FROM label_log l LEFT JOIN brands b ON b.id = l.brand_id ORDER BY l.id DESC LIMIT 100') as $r) {
    $read = trim($r['brand'] . ' ' . $r['name']); $res = h($R[$r['result']] ?? $r['result']);
    if ($r['zh'] !== null && $r['result'] !== 'other') $res .= '：' . h($r['zh']);
    if ($r['sake_id'] !== '') $res .= '（<a href="?p=data&amp;e=sakes&amp;id=' . h(rawurlencode($r['sake_id'])) . '">' . h($r['sake_id']) . '</a>）';
    $b .= '<tr><td>' . h(substr((string)$r['at'], 5, 11)) . '</td><td>' . ($r['src'] === 'line' ? 'LINE' : '網站') . '</td><td>' . h($read !== '' ? $read : '（看不清楚）') . '<br><small>' . h(($K[$r['kind']] ?? $r['kind']) . '・' . ($C[$r['confidence']] ?? '')) . '</small></td><td>' . $res . '</td></tr>';
  }
  page('拍酒標紀錄', $b . '</table></div>');
}

// ---- 匯入酒結び（Sake-Musubi）石川縣開放資料：先預覽、按確認才匯入 ----
function musubi_page(PDO $db, string $me, string $csrf): void {
  require_once dirname(__DIR__) . '/inc/musubi.php';
  $do = $_SERVER['REQUEST_METHOD'] === 'POST' ? post('do', 30) : '';
  $load = function (): string { // 上傳檔案優先，沒有就從酒結び下載
    $f = $_FILES['musubi_file'] ?? null;
    if (is_array($f) && ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
      if ($f['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name']) || $f['size'] > MUSUBI_MAX_BYTES) throw new DomainException('檔案沒有上傳成功（上限 10 MB）');
      return (string)file_get_contents($f['tmp_name']);
    }
    return musubi_fetch();
  };
  $b = '<div class="card"><h2>酒結び石川縣開放資料</h2><p>石川縣約 770 支酒款的規格（特定名稱、精米步合、酒精度、日本酒度、酸度、酵母、容量、使用米）。授權 CC BY 4.0：網站的酒款頁與服務條款會標示出處。</p>'
    . '<ul><li>只匯能對回杉玉錄既有銘柄的酒款；對不上的列出來，不硬湊。</li><li>已經匯過的（以酒結び編號辨認）會跳過，不會重複、也不會蓋掉後台改過的內容。</li><li>簡易描述留白、毛哥評論關閉；匯入後就上架（網站' . site_eta() . '更新）。</li><li>網站不顯示「蔵元確認」，也不說是酒造官方數據。</li></ul>'
    . '<p>已匯入 <b>' . count(musubi_have($db)) . '</b> 支。</p>'
    . '<form method="post" enctype="multipart/form-data">' . $csrf . '<label>主機下載不到時，可以先用電腦下載 <a href="' . h(MUSUBI_URL) . '" target="_blank" rel="noopener">sake_ishikawa.json</a> 再上傳（選填）<input type="file" name="musubi_file" accept=".json,application/json"></label>'
    . '<button name="do" value="musubi_preview">讀取最新資料並預覽</button></form></div>';
  if ($do === 'musubi_preview' || $do === 'musubi_import') {
    try { $plan = musubi_plan($db, musubi_parse($load())); }
    catch (DomainException $e) { page('匯入酒結び', '<p class="msg bad">' . h($e->getMessage()) . '</p>' . $b); }
    $have = musubi_have($db); $new = array_values(array_filter($plan['rows'], function ($r) use ($have) { return !isset($have[$r['source_id']]); }));
    if ($do === 'musubi_import') {
      if ((string)count($new) !== post('expect', 10)) go('p=musubi', '資料在預覽後有變動，請重新預覽再匯入。');
      $db->beginTransaction();
      try { $n = musubi_import($db, $plan); audit_any($db, $me, '匯入酒結び酒款', 'musubi:' . $plan['version'], null, ['added' => $n, 'version' => $plan['version']]); $db->commit(); }
      catch (Throwable $e) { $db->rollBack(); go('p=musubi', '沒有匯入：' . ($e instanceof DomainException ? $e->getMessage() : '資料庫發生錯誤') . '。'); }
      go('p=data&e=sakes', "已匯入 {$n} 支酒結び酒款，網站" . site_eta() . '自動更新。');
    }
    $byb = []; foreach ($new as $r) $byb[$r['brand']] = ($byb[$r['brand']] ?? 0) + 1; arsort($byb);
    $pv = '<div class="card"><h2>預覽（資料版本 ' . h($plan['version']) . '）</h2><p>對得上銘柄 <b>' . count($plan['rows']) . '</b> 支，其中新的 <b>' . count($new) . '</b> 支、已匯過 ' . (count($plan['rows']) - count($new)) . ' 支；對不上 <b>' . count($plan['miss']) . '</b> 支。</p>';
    if ($new) {
      $pv .= '<p>新酒款分屬 ' . count($byb) . ' 個銘柄：' . h(implode('、', array_map(function ($k, $v) { return "$k $v"; }, array_keys($byb), $byb))) . '</p>';
      $pv .= '<details><summary>看前 30 支會怎麼存</summary><table><tr><th>銘柄</th><th>酒款名</th><th>規格</th><th>酒結び原名</th></tr>';
      foreach (array_slice($new, 0, 30) as $r) $pv .= '<tr><td>' . h($r['brand']) . '</td><td>' . h($r['name']) . '</td><td>' . h(implode('・', array_filter([$r['grade'], $r['polish'] !== null ? '精米' . $r['polish'] . '%' : '', $r['abv'] !== '' ? $r['abv'] . '%' : '', $r['smv'] !== '' ? '日本酒度' . $r['smv'] : '', $r['ml'] ? $r['ml'] . 'ml' : '']))) . '</td><td><small>' . h($r['orig']) . '</small></td></tr>';
      $pv .= '</table></details>';
      $pv .= '<form method="post" enctype="multipart/form-data">' . $csrf . '<input type="hidden" name="expect" value="' . count($new) . '"><p>確認後會重新下載一次再匯入' . (isset($_FILES['musubi_file']) && ($_FILES['musubi_file']['error'] ?? 4) === UPLOAD_ERR_OK ? '（剛才是上傳檔案的話，請再選一次同一個檔案）<input type="file" name="musubi_file" accept=".json,application/json">' : '') . '。</p><button name="do" value="musubi_import" class="ok">確認匯入 ' . count($new) . ' 支</button></form>';
    } else $pv .= '<p class="msg">沒有新的酒款需要匯入。</p>';
    if ($plan['miss']) {
      $g = []; foreach ($plan['miss'] as $m) $g[$m['brewery'] . '｜' . $m['why']][] = $m['name']; uasort($g, function ($a, $b) { return count($b) <=> count($a); });
      $pv .= '<details><summary>對不上的 ' . count($plan['miss']) . ' 支（多半是 Sakenowa 沒有收錄這個銘柄）</summary>';
      foreach ($g as $k => $v) $pv .= '<p><b>' . h($k) . '</b>（' . count($v) . ' 支）：' . h(implode('、', $v)) . '</p>';
      $pv .= '</details>';
    }
    page('匯入酒結び：預覽', $pv . '</div>' . $b);
  }
  page('匯入酒結び', $b);
}
