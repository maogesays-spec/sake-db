<?php
// 杉玉錄後台
declare(strict_types=1);
require dirname(__DIR__) . '/inc/source.php';
require dirname(__DIR__) . '/inc/notify.php';

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header("Content-Security-Policy: default-src 'none'; style-src 'self'; script-src 'self'; img-src 'self' https:; form-action 'self'; connect-src 'self'; frame-ancestors 'none'; base-uri 'none'"); // connect-src：表單的銘柄搜尋
ini_set('display_errors', '0');

function h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function post(string $k, int $max = 1000): string {
  $v = $_POST[$k] ?? '';
  if (!is_string($v) || !mb_check_encoding($v, 'UTF-8')) return '';
  return mb_substr(trim($v), 0, $max, 'UTF-8');
}
function go(string $qs, string $msg = ''): void { if ($msg !== '') $_SESSION['msg'] = $msg; header('Location: /manage/' . ($qs !== '' ? '?' . $qs : ''), true, 303); exit; }
function page(string $title, string $body, bool $nav = true): void {
  $m = $_SESSION['msg'] ?? ''; unset($_SESSION['msg']);
  $ver = function (string $f): string { return '/manage/' . $f . '?v=' . substr((string)md5_file(__DIR__ . '/' . $f), 0, 10); }; // 檔案一更新網址就跟著變，避免 Cloudflare 與瀏覽器繼續用舊檔
  echo '<!doctype html><html lang="zh-Hant"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . h($title) . '｜杉玉錄後台</title><link rel="icon" type="image/png" sizes="32x32" href="/assets/icon-32.png"><link rel="stylesheet" href="' . $ver('admin.css') . '"><script src="' . $ver('admin.js') . '" defer></script></head><body>'
    . '<div class="test">正式網站：儲存後，網站' . site_eta() . '自動更新；API 與 LINE 的店家資料立即更新</div>'
    . ($nav ? '<nav><a href="/" class="home">← 回前台網站</a><a href="/manage/">店家審核</a><a href="/manage/?p=slots">哪裡買排序</a><a href="/manage/?p=inbox">聯絡訊息' . (($GLOBALS['UNREAD'] ?? 0) > 0 ? ' <span class="badge">' . (int)$GLOBALS['UNREAD'] . '</span>' : '') . '</a><a href="/manage/?p=data&amp;e=awards">得獎</a><a href="/manage/?p=data&amp;e=brand_extras">銘柄補充</a><a href="/manage/?p=data&amp;e=sakes">酒款</a><a href="/manage/?p=guide">專欄</a><a href="/manage/?p=ads">廣告</a><a href="/manage/?p=plans">店家方案</a><a href="/manage/?p=ask">問毛哥 AI</a><a href="/manage/?p=site">網站設定</a><a href="/manage/?p=backup">備份與匯出' . (bk_late() ? ' <span class="badge">!</span>' : '') . '</a><a href="/manage/?p=log">操作紀錄</a><a href="/manage/?p=security">登入安全</a><form method="post"><input type="hidden" name="csrf" value="' . h($_SESSION['csrf']) . '"><button name="do" value="logout">登出</button></form></nav>' : '')
    . '<main>' . ($nav && empty($_SESSION['otp']) ? '<p class="msg bad">尚未啟用手機驗證碼。<a href="/manage/?p=security">現在設定</a></p>' : '') . '<h1>' . h($title) . '</h1>' . ($m !== '' ? '<p class="msg" role="status">' . h($m) . '</p>' : '') . $body . '</main></body></html>';
  exit;
}
function fail(string $msg, int $code = 500): void { http_response_code($code); page('無法使用', '<p class="msg bad">' . h($msg) . '</p>', false); }

session_name('sakego_manage');
session_set_cookie_params(['lifetime' => 0, 'path' => '/manage/', 'secure' => true, 'httponly' => true, 'samesite' => 'Strict']);
ini_set('session.use_strict_mode', '1');
session_start();
if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(24));
$csrf = '<input type="hidden" name="csrf" value="' . h($_SESSION['csrf']) . '">';
$isPost = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
if ($isPost && !hash_equals($_SESSION['csrf'], post('csrf'))) fail('頁面已過期，請回上一頁重新整理後再試。', 403);

$cfg = app_config();
if (!$cfg) fail('找不到設定檔 sakego-config.php。請把它放在網站資料夾的上一層。', 503);
if (isset($cfg['_error'])) fail('設定檔 sakego-config.php 格式有錯（' . $cfg['_error'] . '）。請檢查每一行的引號，以及行尾的逗號。', 503);
try { $db = app_db(); $users = (int)$db->query('SELECT COUNT(*) FROM admin_users')->fetchColumn(); }
catch (Throwable $e) { fail('連不上資料庫，或還沒匯入資料。請檢查設定檔的資料庫名稱、使用者、密碼，以及 phpMyAdmin 的匯入結果。', 503); }

// ---- 第一次使用：建立管理員 ----
if ($users === 0) {
  $e = '';
  if ($isPost && post('do') === 'setup') {
    $code = (string)($cfg['setup_code'] ?? ''); $u = post('u', 50); $pw = (string)($_POST['pw'] ?? '');
    if (strlen($code) < 20) $e = '設定檔的 setup_code 至少要 20 個字。';
    elseif (!hash_equals($code, post('code', 200))) { usleep(800000); $e = '設定碼不正確。'; }
    elseif (!preg_match('/^[A-Za-z0-9_.-]{3,50}$/', $u)) $e = '帳號請用 3–50 個英文、數字。';
    elseif (strlen($pw) < 12 || strlen($pw) > 72) $e = '密碼請用 12–72 個字元。';
    elseif ($pw !== (string)($_POST['pw2'] ?? '')) $e = '兩次密碼不一樣。';
    else { $db->prepare('INSERT INTO admin_users (username, password_hash) VALUES (?, ?)')->execute([$u, password_hash($pw, PASSWORD_BCRYPT)]); go('', '管理員已建立，請登入。'); }
  }
  page('建立管理員', ($e ? '<p class="msg bad">' . h($e) . '</p>' : '') . '<form method="post" class="card">' . $csrf
    . '<label>設定碼（設定檔裡的 setup_code）<input name="code" type="password" required autocomplete="off"></label><label>帳號<input name="u" required autocomplete="username"></label>'
    . '<label>密碼（至少 12 個字元）<input name="pw" type="password" required minlength="12" autocomplete="new-password"></label><label>再輸入一次密碼<input name="pw2" type="password" required autocomplete="new-password"></label><button name="do" value="setup" class="ok">建立</button></form>', false);
}

// ---- 登入 ----
if ($isPost && post('do') === 'logout') { $_SESSION = []; session_destroy(); header('Location: /manage/', true, 303); exit; }
require __DIR__ . '/login.php';
$me = login_gate($db, $csrf, $isPost);
require_once __DIR__ . '/inbox.php'; $db->exec(PRIVATE_SQL); ids_ready($db);
$UNREAD = 0; if (!empty($_SESSION['otp'])) { try { $UNREAD = (int)$db->query("SELECT COUNT(*) FROM messages WHERE status = 'new'")->fetchColumn(); } catch (PDOException $e) { } } // 還沒有任何訊息時，資料表可能還沒建立

function audit(PDO $db, string $me, string $action, int $id, $before, $after): void {
  $j = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
  $db->prepare('INSERT INTO audit_log (username, action, target, before_json, after_json) VALUES (?,?,?,?,?)')->execute([$me, $action, 'shop:' . $id, json_encode($before, $j), json_encode($after, $j)]);
}
function shop(PDO $db, int $id, bool $lock = false): ?array { $q = $db->prepare('SELECT * FROM shops WHERE id = ?' . ($lock ? ' FOR UPDATE' : '')); $q->execute([$id]); return $q->fetch() ?: null; }
function address_key(string $s): string {
  if (class_exists('Normalizer')) $s = (string)Normalizer::normalize($s, Normalizer::FORM_KC); else $s = mb_convert_kana($s, 'as', 'UTF-8');
  return (string)preg_replace('/\s+/u', '', str_replace('臺', '台', $s));
}
function set_brands(PDO $db, int $id, string $list): ?string { // 成功回 null，失敗回錯誤
  $ids = array_values(array_unique(array_map('intval', array_filter(preg_split('/[,，、\s]+/u', $list) ?: [], 'strlen'))));
  foreach ($ids as $b) { $q = $db->prepare('SELECT 1 FROM brands WHERE id = ? AND seq IS NOT NULL'); $q->execute([$b]); if (!$q->fetchColumn()) return "銘柄編號 {$b} 不存在"; }
  $q = $db->prepare('SELECT brand_id FROM shop_brands WHERE shop_id = ?'); $q->execute([$id]); $cur = array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
  foreach (array_diff($cur, $ids) as $b) $db->prepare('DELETE FROM shop_brands WHERE shop_id = ? AND brand_id = ?')->execute([$id, $b]);
  foreach ($ids as $i => $b) $db->prepare(in_array($b, $cur, true) ? 'UPDATE shop_brands SET pos = ? WHERE shop_id = ? AND brand_id = ?' : 'INSERT INTO shop_brands (pos, shop_id, brand_id) VALUES (?,?,?)')->execute([$i, $id, $b]);
  return null;
}
function brand_ids(PDO $db, int $id): string { $q = $db->prepare('SELECT brand_id FROM shop_brands WHERE shop_id = ? ORDER BY pos'); $q->execute([$id]); return implode(',', $q->fetchAll(PDO::FETCH_COLUMN)); }

function geo_from(string $reason): string { return strpos($reason, 'OpenStreetMap') === 0 ? 'OpenStreetMap 門牌相符' : '毛毛種子名單'; }
// 比對差異裡的手機：加密過的先解開
function sug_plain(array $g, string $k): string { $v = (string)$g[$k]; if ($g['field'] !== 'phone' || !preg_match('/^v\d:/', $v)) return $v; try { return dec($v, 'sug-phone:' . $g['id']); } catch (Throwable $e) { return ''; } }
function sug_show(array $g, string $k): string { $v = sug_plain($g, $k); return $g['field'] === 'phone' && is_mobile($v) ? mask_phone($v) : $v; }
const PLAIN_PRIVATE = "s.phone_public = 0 AND s.phone <> ''"; // 不公開、但還沒加密的手機
$LABEL = ['approved' => '通過', 'pending' => '待審核', 'rejected' => '退回'];

// ---- 其他資料、備份 ----
$p = is_string($_GET['p'] ?? null) ? $_GET['p'] : '';
// 銘柄搜尋：表單「輸入名稱自動帶出編號」用（登入後才能用；只回公開的銘柄資料）
if ($p === 'musubi') { require __DIR__ . '/data.php'; musubi_page($db, $me, $csrf); }
if ($p === 'photos') { require __DIR__ . '/data.php'; require __DIR__ . '/photos.php'; photos_page($db, $me, $csrf, $isPost); } // 照片投稿（酒友提供，待審）
if ($p === 'sakeexport') { require __DIR__ . '/data.php'; sake_export($db, $me); } // 匯出酒款（CSV，照目前篩選）
if ($p === 'brandexport') { require __DIR__ . '/data.php'; brand_export($db, $me); } // 匯出銘柄（CSV）
if ($p === 'ids') { require __DIR__ . '/data.php'; require __DIR__ . '/ids.php'; ids_page($db, $me, $csrf, $isPost); } // 銘柄對照：疑似同筆、未對應清單、回填 Sakenowa 編號
if ($p === 'sakeops') { require __DIR__ . '/data.php'; sake_ops_page($db, $me, $csrf, $isPost); } // 酒款批次紀錄、整批還原
if ($p === 'sakeimport') { require __DIR__ . '/data.php'; require __DIR__ . '/imports.php'; imp_upload_page($db, $me, $csrf, $isPost); } // 匯入酒款清單（CSV）：上傳 → 預覽 → 確認寫入
if ($p === 'pending') { require __DIR__ . '/data.php'; require __DIR__ . '/imports.php'; imp_pending_page($db, $me, $csrf, $isPost); } // 匯入待處理（人工判斷）
if ($p === 'imports') { require __DIR__ . '/data.php'; require __DIR__ . '/imports.php'; imp_batches_page($db, $me); } // 匯入批次紀錄
if ($p === 'dupscan') { require __DIR__ . '/data.php'; require __DIR__ . '/imports.php'; dupscan_page($db, $me, $csrf, $isPost); } // 全庫重複檢查
if ($p === 'labellog') { require __DIR__ . '/data.php'; label_log_page($db); }
if ($p === 'sake_read') { require __DIR__ . '/sake-read.php'; sake_read_api($db, $me); } // 後台「拍照建檔」（回 JSON）
if ($p === 'brands') {
  header('Content-Type: application/json; charset=utf-8');
  $bq = is_string($_GET['q'] ?? null) ? mb_substr(trim($_GET['q']), 0, 40, 'UTF-8') : '';
  $ids = is_string($_GET['ids'] ?? null) ? array_slice(array_values(array_unique(array_filter(array_map('intval', preg_split('/[,，、\s]+/u', $_GET['ids'], -1, PREG_SPLIT_NO_EMPTY) ?: [])))), 0, 50) : [];
  $sel = 'SELECT b.id, b.zh, b.name, w.zh wz, a.zh az FROM brands b JOIN breweries w ON w.id = b.brewery_id JOIN areas a ON a.id = w.area_id WHERE b.seq IS NOT NULL AND ';
  if ($ids) { $q = $db->prepare($sel . 'FIND_IN_SET(b.id, ?)'); $q->execute([implode(',', $ids)]); } // SQL 固定，編號（已轉整數）以參數傳入
  elseif ($bq !== '') {
    $e = addcslashes($bq, '%_\\'); $like = '%' . $e . '%'; $pre = $e . '%';
    $q = $db->prepare($sel . '(b.zh LIKE ? OR b.name LIKE ? OR w.zh LIKE ? OR w.name LIKE ? OR b.id = ?) ORDER BY (b.zh = ? OR b.name = ?) DESC, (b.zh LIKE ? OR b.name LIKE ?) DESC, CHAR_LENGTH(b.zh), b.id LIMIT 12');
    $q->execute([$like, $like, $like, $like, ctype_digit($bq) ? (int)$bq : -1, $bq, $bq, $pre, $pre]);
  } else { echo '[]'; exit; }
  $o = []; foreach ($q as $r) $o[] = ['id' => (int)$r['id'], 'zh' => $r['zh'], 'name' => $r['name'], 'brewery' => $r['wz'], 'area' => $r['az']];
  echo json_encode($o, JSON_UNESCAPED_UNICODE); exit;
}
if ($p === 'data' || $p === 'guide' || $p === 'site' || $p === 'ads' || $p === 'plans') { require __DIR__ . '/data.php'; if ($p === 'site') site_page($db, $me, $csrf, $isPost); if ($p === 'ads') ads_page($db, $me, $csrf, $isPost); if ($p === 'plans') plans_page($db, $me, $csrf, $isPost); if ($p === 'data') data_page($db, $me, $csrf, $isPost); guide_page($db, $me, $csrf, $isPost); }
if ($p === 'inbox') { require_once dirname(__DIR__) . '/inc/export.php'; inbox_page($db, $me, $csrf, $isPost); }
if ($p === 'security') security_page($db, $me, $csrf, $isPost);
if ($p === 'ask') { require __DIR__ . '/ask.php'; ask_page($db, $me, $csrf, $isPost); }
if ($p === 'slots') { require __DIR__ . '/slots.php'; slots_page($db, $me, $csrf, $isPost); }
if ($p === 'backup') { require __DIR__ . '/backup.php'; backup_page($db, $me, $csrf, $isPost); }

// ---- 動作 ----
if ($isPost) {
  $do = post('do');
  if ($do === 'geo_accept') { // 一次採用多家的座標建議
    $ids = array_slice(array_unique(array_filter(array_map('intval', (array)($_POST['ids'] ?? [])))), 0, 200); $done = 0;
    $db->beginTransaction();
    try {
      foreach ($ids as $id) {
        $s = shop($db, $id, true); $q = $db->prepare("SELECT * FROM shop_suggestions WHERE shop_id = ? AND field = 'geo' AND status = 'open'"); $q->execute([$id]); $g = $q->fetch();
        $xy = $g ? parse_geo($g['proposed_value']) : null; if (!$s || !$xy || $s['geo_text'] !== '') continue;
        $db->prepare('UPDATE shops SET geo_text = ?, lat = ?, lng = ?, geo_source = ?, geo_checked_at = NOW() WHERE id = ?')->execute([$g['proposed_value'], $xy[0], $xy[1], geo_from($g['reason']), $id]);
        $db->prepare("UPDATE shop_suggestions SET status = 'accepted', decided_by = ?, decided_at = NOW() WHERE id = ?")->execute([$me, $g['id']]);
        audit($db, $me, '採用座標', $id, ['geo' => ''], ['geo' => $g['proposed_value']]); $done++;
      }
      $db->commit();
    } catch (Throwable $e) { $db->rollBack(); go(post('back', 200), '沒有儲存：資料庫發生錯誤，所有店家維持原狀。'); }
    go(post('back', 200), "已採用 {$done} 家的座標。沒有座標建議或已經有座標的店沒有變動。");
  }
  if ($do === 'phone_encrypt') { // 把舊資料裡不公開的手機一次加密
    if (!data_key_ready()) go('', '沒有變動：設定檔還沒有 data_key。');
    $db->beginTransaction(); $n = 0;
    try {
      foreach ($db->query('SELECT s.id, s.phone FROM shops s WHERE ' . PLAIN_PRIVATE . ' FOR UPDATE')->fetchAll() as $r) { shop_phone_save($db, (int)$r['id'], $r['phone'], false); $n++; }
      foreach ($db->query("SELECT * FROM shop_suggestions WHERE field = 'phone' FOR UPDATE")->fetchAll() as $g) {
        $v = []; foreach (['current_value', 'proposed_value'] as $k) $v[] = is_mobile($g[$k]) ? enc($g[$k], 'sug-phone:' . $g['id']) : $g[$k];
        $db->prepare('UPDATE shop_suggestions SET current_value = ?, proposed_value = ? WHERE id = ?')->execute([$v[0], $v[1], $g['id']]);
      }
      msg_audit($db, $me, '加密不公開手機', 'shops', null, ['count' => $n]); $db->commit();
    } catch (Throwable $e) { $db->rollBack(); go('', '沒有變動：加密失敗，所有電話維持原狀。'); }
    go('', "已加密 {$n} 支不公開的手機。");
  }
  if (isset($LABEL[$do])) { // 通過／退回／改回待審核：可一次多家
    $ids = array_slice(array_unique(array_filter(array_map('intval', (array)($_POST['ids'] ?? [])))), 0, 200);
    $note = post('note', 500); $done = 0; $skip = [];
    if (!$ids) go(post('back', 200), '請先勾選店家。');
    $db->beginTransaction();
    try {
      foreach ($ids as $id) {
        $s = shop($db, $id, true); if (!$s) continue;
        if ($do === 'approved' && $s['review_lock'] !== '') { $skip[] = $s['name']; continue; }
        $db->prepare('UPDATE shops SET review_status = ?, enabled = ?, reviewed_by = ?, reviewed_at = NOW(), review_note = IF(? = \'\', review_note, ?) WHERE id = ?')->execute([$do, $do === 'approved' ? 1 : 0, $me, $note, $note, $id]);
        audit($db, $me, '審核：' . $LABEL[$do], $id, ['review_status' => $s['review_status'], 'enabled' => (int)$s['enabled']], ['review_status' => $do, 'enabled' => $do === 'approved' ? 1 : 0, 'note' => $note]);
        $done++;
      }
      $db->commit();
    } catch (Throwable $e) { $db->rollBack(); go(post('back', 200), '沒有儲存：資料庫發生錯誤，所有店家維持原狀。'); }
    go(post('back', 200), "已將 {$done} 家設為「{$LABEL[$do]}」。" . ($skip ? '鎖住未處理：' . implode('、', $skip) . '。' : ''));
  }
  $id = (int)post('id', 10); $back = 'shop=' . $id;
  if ($do === 'suggest' && $id) { // 接受或忽略新檔案的差異
    $sid = (int)post('sid', 10); $accept = post('accept') === '1';
    $db->beginTransaction();
    try {
      $s = shop($db, $id, true); $q = $db->prepare("SELECT * FROM shop_suggestions WHERE id = ? AND shop_id = ? AND status = 'open'"); $q->execute([$sid, $id]); $g = $q->fetch();
      if (!$s || !$g) throw new DomainException('這筆差異已經處理過了。');
      if ($accept) {
        $v = sug_plain($g, 'proposed_value');
        if ($g['field'] === 'brands') { $err = set_brands($db, $id, $v); if ($err) throw new DomainException($err); }
        elseif ($g['field'] === 'phone') shop_phone_save($db, $id, $v, !is_mobile($v));
        elseif ($g['field'] === 'name') $db->prepare('UPDATE shops SET name = ? WHERE id = ?')->execute([$v, $id]);
        elseif ($g['field'] === 'type') $db->prepare('UPDATE shops SET type = ? WHERE id = ?')->execute([$v, $id]);
        elseif ($g['field'] === 'geo') { $p = parse_geo($v); if (!$p) throw new DomainException('座標格式不正確。'); $db->prepare("UPDATE shops SET geo_text = ?, lat = ?, lng = ?, geo_source = ?, geo_checked_at = NOW() WHERE id = ?")->execute([$v, $p[0], $p[1], geo_from($g['reason']), $id]); }
      }
      $db->prepare('UPDATE shop_suggestions SET status = ?, decided_by = ?, decided_at = NOW() WHERE id = ?')->execute([$accept ? 'accepted' : 'dismissed', $me, $sid]);
      audit($db, $me, $accept ? '採用新資料' : '保留原資料', $id, [$g['field'] => sug_show($g, 'current_value')], [$g['field'] => sug_show($g, $accept ? 'proposed_value' : 'current_value')]);
      $db->commit();
    } catch (DomainException $e) { $db->rollBack(); go($back, '沒有儲存：' . $e->getMessage()); }
    catch (Throwable $e) { $db->rollBack(); go($back, '沒有儲存：資料庫發生錯誤。'); }
    go($back, $accept ? '已採用新資料。' : '已保留原資料。');
  }
  if ($do === 'phone_show' && $id) {
    if (empty($_SESSION['otp'])) go($back, '要先啟用手機驗證碼。');
    if (($e = msg_otp($db, $me)) !== '') go($back, $e);
    msg_audit($db, $me, '查看不公開手機', 'shop:' . $id); $_SESSION['phone_show'] = $id; go($back);
  }
  if ($do === 'save' && $id) { // 修改店家資料
    $n = ['name' => post('name', 200), 'type' => post('type', 30), 'city' => post('city', 20), 'address' => post('address', 300), 'phone' => post('phone', 50), 'url' => post('url', 500), 'note' => post('note', 1000), 'geo_text' => post('geo', 60)];
    $g = $n['geo_text'] !== '' ? parse_geo($n['geo_text']) : null; $ver = post('verified', 10);
    $bad = $n['name'] === '' ? '店名不能空白' : (!in_array($n['type'], SHOP_TYPES, true) ? '類型不正確' : (!in_array($n['city'], TW_CITIES, true) ? '縣市不正確' : ($n['geo_text'] !== '' && !$g ? '座標請填「緯度, 經度」，且要在台灣範圍內' : ($n['url'] !== '' && !preg_match('#^https?://\S+$#', $n['url']) ? '網址要以 https:// 開頭' : ($ver !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $ver) ? '確認日期格式不正確' : '')))));
    if ($bad) go($back, '沒有儲存：' . $bad . '。');
    $db->beginTransaction();
    try {
      $s = shop($db, $id, true); if (!$s) throw new DomainException('找不到店家。');
      $before = brand_ids($db, $id); $err = set_brands($db, $id, post('brands', 1000)); if ($err) throw new DomainException($err . '。');
      $lock = $s['review_lock'];
      if ($lock !== '' && isset($_POST['unlock'])) { if ($ver === '') throw new DomainException('解除鎖定前，請填電話確認日期。'); $lock = ''; }
      $geoNew = $n['geo_text'] !== $s['geo_text'];
      $db->prepare('UPDATE shops SET name=?, type=?, city=?, address=?, address_key=?, url=?, note=?, geo_text=?, lat=?, lng=?, geo_source=?, geo_checked_at=IF(?, NOW(), geo_checked_at), last_verified_at=?, review_lock=? WHERE id=?')
        ->execute([$n['name'], $n['type'], $n['city'], $n['address'], $n['address'] !== '' ? address_key($n['address']) : 'no-address-' . $id, $n['url'], $n['note'], $n['geo_text'], $g ? $g[0] : null, $g ? $g[1] : null, $geoNew ? '後台人工填寫' : $s['geo_source'], $geoNew ? 1 : 0, $ver !== '' ? $ver : null, $lock, $id]);
      // 不公開的手機不會帶進表單：留空＝沿用原本的，勾選清除才刪掉
      $old = private_phone($db, $id); if ($old === '' && !$s['phone_public']) $old = $s['phone'];
      $new = $n['phone'] !== '' ? $n['phone'] : ($old !== '' && !isset($_POST['phone_clear']) ? $old : '');
      shop_phone_save($db, $id, $new, isset($_POST['phone_public']));
      $a = shop($db, $id); $diffB = $diffA = [];
      foreach ($a as $k => $v) if ((string)$v !== (string)$s[$k]) { $diffB[$k] = $s[$k]; $diffA[$k] = $v; }
      if ($old !== '' ? $old !== $new : ($new !== $s['phone'])) { $diffB['phone'] = $old !== '' ? $old : $s['phone']; $diffA['phone'] = $new; }
      foreach (['diffB', 'diffA'] as $x) if (isset($$x['phone']) && is_mobile((string)$$x['phone'])) $$x['phone'] = mask_phone((string)$$x['phone']); // 操作紀錄不留完整手機
      $after = brand_ids($db, $id); if ($after !== $before) { $diffB['brands'] = $before; $diffA['brands'] = $after; }
      if ($diffA) audit($db, $me, '修改資料', $id, $diffB, $diffA);
      $db->commit();
    } catch (DomainException $e) { $db->rollBack(); go($back, '沒有儲存：' . $e->getMessage()); }
    catch (Throwable $e) { $db->rollBack(); go($back, $e instanceof PDOException && $e->getCode() === '23000' ? '沒有儲存：這個地址已經有另一家店。' : '沒有儲存：資料庫發生錯誤。'); }
    go($back, '已儲存。');
  }
  go('', '沒有這個動作。');
}

// ---- 操作紀錄 ----
if ($p === 'log') {
  $hide = function ($v): string { return (string)preg_replace('/(?<!\d)09\d{2}[-\s]?\d{3}[-\s]?(\d{3})(?!\d)/', '＊＊＊＊-＊＊＊-$1', (string)$v); }; // 舊紀錄裡的手機只顯示末 3 碼
  $b = '<table><tr><th>時間<th>帳號<th>動作<th>店家<th>原本<th>改成</tr>';
  foreach ($db->query("SELECT l.*, s.name FROM audit_log l LEFT JOIN shops s ON l.target = CONCAT('shop:', s.id) ORDER BY l.id DESC LIMIT 300") as $r)
    $b .= '<tr><td>' . h($r['at']) . '<td>' . h($r['username']) . '<td>' . h($r['action']) . '<td>' . h($r['name'] ?? $r['target']) . '<td class="s">' . h($hide($r['before_json'])) . '<td class="s">' . h($hide($r['after_json'])) . '</tr>';
  page('操作紀錄', $b . '</table>');
}

// ---- 單一店家 ----
if (isset($_GET['shop'])) {
  $id = (int)$_GET['shop']; $s = shop($db, $id); if (!$s) fail('找不到這家店。', 404);
  try { $priv = private_phone($db, $id); } catch (Throwable $e) { $priv = '（打不開，請檢查 data_key）'; } if ($priv === '' && !$s['phone_public']) $priv = $s['phone'];
  if (!empty($_SESSION['phone_show']) && $_SESSION['phone_show'] === $id) { unset($_SESSION['phone_show']); $show = $priv; header('Refresh: ' . REVEAL_SECONDS . '; url=/manage/?shop=' . $id); } else $show = '';
  $opt = function (array $l, string $v): string { $o = ''; foreach ($l as $x) $o .= '<option' . ($x === $v ? ' selected' : '') . '>' . h($x) . '</option>'; return $o; };
  $b = '<p><a href="/manage/">← 回列表</a></p><p><span class="tag ' . h($s['review_status']) . '">' . h($LABEL[$s['review_status']]) . '</span> ' . ($s['review_status'] === 'approved' && $s['enabled'] ? '目前公開中' . ($s['reviewed_by'] === '' ? '（沿用原網站，尚未審核）' : '') : '目前不公開')
    . ($s['reviewed_by'] !== '' ? '｜' . h($s['reviewed_by']) . ' 於 ' . h($s['reviewed_at']) . ' 審核' : '') . '</p>';
  if ($s['review_lock'] !== '') $b .= '<p class="msg bad">已鎖住，不能通過：' . h($s['review_lock']) . '</p>';
  $b .= '<form method="post" class="bar">' . $csrf . '<input type="hidden" name="ids[]" value="' . $id . '"><input type="hidden" name="back" value="shop=' . $id . '"><input name="note" placeholder="審核備註（選填）" aria-label="審核備註"><button name="do" value="approved" class="ok"' . ($s['review_lock'] !== '' ? ' disabled' : '') . '>通過並公開</button><button name="do" value="rejected" class="no">退回</button><button name="do" value="pending">改回待審核</button></form>';
  $q = $db->prepare("SELECT * FROM shop_suggestions WHERE shop_id = ? AND status = 'open' ORDER BY id"); $q->execute([$id]);
  $names = ['name' => '店名', 'phone' => '電話', 'geo' => '座標', 'type' => '類型', 'brands' => '銘柄'];
  foreach ($q->fetchAll() as $g) {
    $same = $g['current_value'] === $g['proposed_value'];
    $b .= '<form method="post" class="card diff">' . $csrf . '<input type="hidden" name="do" value="suggest"><input type="hidden" name="id" value="' . $id . '"><input type="hidden" name="sid" value="' . (int)$g['id'] . '"><b>' . h($names[$g['field']] ?? $g['field']) . '：' . h($g['reason']) . '</b>'
      . ($same ? '<button name="accept" value="0">已處理</button>' : '<p>原本：' . h($g['current_value'] !== '' ? sug_show($g, 'current_value') : '（空白）') . '<br>新檔案：' . h(sug_show($g, 'proposed_value')) . '</p><button name="accept" value="1" class="ok">採用新資料</button><button name="accept" value="0">保留原本</button>') . '</form>';
  }
  $ids = brand_ids($db, $id);
  $b .= '<form method="post" class="card">' . $csrf . '<input type="hidden" name="id" value="' . $id . '"><h2>店家資料</h2><label>店名<input name="name" required value="' . h($s['name']) . '"></label><label>類型<select name="type">' . $opt(SHOP_TYPES, $s['type']) . '</select></label><label>縣市<select name="city">' . $opt(TW_CITIES, $s['city']) . '</select></label><label>地址<input name="address" value="' . h($s['address']) . '"></label>'
    . ($priv !== '' ? '<label>電話（目前是不公開的手機 ' . h(mask_phone($priv)) . '；不更換就留空）<input name="phone" value="" autocomplete="off"></label><label class="c"><input type="checkbox" name="phone_clear"> 刪除這支手機</label>' : '<label>電話<input name="phone" value="' . h($s['phone']) . '"></label>') . '<label class="c"><input type="checkbox" name="phone_public"' . ($s['phone_public'] ? ' checked' : '') . '> 公開電話（手機請先取得店家同意）</label><label>網址<input name="url" value="' . h($s['url']) . '"></label><label>備註<textarea name="note" rows="3">' . h($s['note']) . '</textarea></label>'
    . '<label>座標（緯度, 經度；空白就不會出現在「附近店家」）<input name="geo" value="' . h($s['geo_text']) . '" placeholder="24.123456, 120.123456"></label><label>有賣的銘柄（輸入名稱搜尋加入；編號用逗號分開）<input name="brands" value="' . h($ids) . '" data-brand="many"></label><label>電話確認日期<input type="date" name="verified" value="' . h($s['last_verified_at']) . '"></label>'
    . ($s['review_lock'] !== '' ? '<label class="c"><input type="checkbox" name="unlock"> 已用電話確認地址，解除鎖定</label>' : '') . '<button name="do" value="save" class="ok">儲存</button></form>';
  if ($show !== '') $b .= '<p class="msg" data-reveal>不公開的手機：<b>' . h($show) . '</b> <button type="button" data-copy="' . h($show) . '">複製</button>　離開這頁或 5 分鐘後會自動隱藏。</p>';
  elseif ($priv !== '' && !empty($_SESSION['otp'])) $b .= '<form method="post" class="card">' . $csrf . '<input type="hidden" name="id" value="' . $id . '"><h2>顯示不公開的手機</h2><p>需要聯絡店家時才打開，每次查看都會留下紀錄。</p><label>手機 App 上的 6 位數字<input name="code" required inputmode="numeric" autocomplete="one-time-code" maxlength="8"></label><button name="do" value="phone_show" class="ok">顯示手機</button></form>';
  if ($ids !== '') { $q = $db->prepare('SELECT b.id, b.zh FROM shop_brands sb JOIN brands b ON b.id = sb.brand_id WHERE sb.shop_id = ? ORDER BY sb.pos'); $q->execute([$id]); $l = []; foreach ($q as $r) $l[] = '<a href="?p=slots&amp;b=' . (int)$r['id'] . '">' . h($r['zh']) . '（' . (int)$r['id'] . '）</a>'; $b .= '<p>目前銘柄（點銘柄可調整店家順序）：' . implode('、', $l) . '</p>'; }
  $bq = is_string($_GET['bq'] ?? null) ? mb_substr(trim($_GET['bq']), 0, 40, 'UTF-8') : '';
  $b .= '<form class="bar"><input type="hidden" name="shop" value="' . $id . '"><input name="bq" value="' . h($bq) . '" placeholder="查銘柄編號，例如 西條鶴" aria-label="查銘柄編號"><button>查詢</button></form>';
  if ($bq !== '') {
    $like = '%' . addcslashes($bq, '%_\\') . '%';
    $q = $db->prepare('SELECT b.id, b.zh, b.name, w.zh wz, a.zh az FROM brands b JOIN breweries w ON w.id = b.brewery_id JOIN areas a ON a.id = w.area_id WHERE b.seq IS NOT NULL AND (b.zh LIKE ? OR b.name LIKE ? OR w.zh LIKE ?) ORDER BY CHAR_LENGTH(b.zh), b.id LIMIT 30'); $q->execute([$like, $like, $like]);
    $b .= '<table><tr><th>編號<th>銘柄<th>原名<th>酒造<th>產地</tr>'; foreach ($q as $r) $b .= '<tr><td>' . (int)$r['id'] . '<td>' . h($r['zh']) . '<td>' . h($r['name']) . '<td>' . h($r['wz']) . '<td>' . h($r['az']) . '</tr>'; $b .= '</table>';
  }
  $src = preg_match('#^https?://#', $s['source_url']) ? '<a href="' . h($s['source_url']) . '" target="_blank" rel="noopener noreferrer">開啟資料來源</a>' : '無';
  $b .= '<h2>查證資訊</h2><p>來源：' . h($s['source']) . '｜' . $src . '｜信心：' . h($s['confidence'] ?: '未填') . '｜查證日：' . h($s['desk_checked_at'] ?? '未填') . '<br>查證狀態：' . h($s['verification_status'] ?: '未填') . '<br>新檔案銘柄：' . h($s['brands_raw'] ?: '未填') . '</p>'
    . ($s['address'] !== '' ? '<p><a target="_blank" rel="noopener noreferrer" href="https://www.google.com/maps/search/?api=1&amp;query=' . rawurlencode($s['address']) . '">在 Google 地圖查地址</a></p>' : '');
  page($s['name'], $b);
}

// ---- 列表 ----
$T = ['pending' => ['待審核', "s.review_status = 'pending'"], 'live' => ['公開中・尚未審核', "s.review_status = 'approved' AND s.reviewed_by = ''"], 'approved' => ['已通過', "s.review_status = 'approved' AND s.reviewed_by <> ''"], 'rejected' => ['已退回', "s.review_status = 'rejected'"], 'all' => ['全部', '1=1']];
$F = ['' => ['不篩選', '1=1'], 'geo' => ['缺座標', "s.geo_text = ''"], 'mobile' => ['手機號碼', "(s.phone LIKE '09%' OR EXISTS (SELECT 1 FROM shop_private v WHERE v.shop_id = s.id))"], 'nophone' => ['沒有電話', "s.phone = '' AND NOT EXISTS (SELECT 1 FROM shop_private v WHERE v.shop_id = s.id)"], 'mid' => ['信心中', "s.confidence IN ('中', 'medium')"], 'geosug' => ['有座標建議', "EXISTS (SELECT 1 FROM shop_suggestions x WHERE x.shop_id = s.id AND x.field = 'geo' AND x.status = 'open')"], 'diff' => ['有差異要選', "EXISTS (SELECT 1 FROM shop_suggestions x WHERE x.shop_id = s.id AND x.status = 'open')"], 'lock' => ['鎖住', "s.review_lock <> ''"]];
$t = 'pending'; foreach (array_keys($T) as $k) if ($k === ($_GET['t'] ?? null)) $t = $k; // 篩選條件只取自上面的清單
$f = ''; foreach (array_keys($F) as $k) if ($k === ($_GET['f'] ?? null)) $f = $k;
$b = '<div class="tabs">';
foreach ($T as $k => $v) $b .= '<a href="?t=' . $k . '"' . ($k === $t ? ' class="on"' : '') . '>' . h($v[0]) . ' ' . (int)$db->query('SELECT COUNT(*) FROM shops s WHERE ' . $v[1])->fetchColumn() . '</a>';
$b .= '</div><div class="tabs small">';
foreach ($F as $k => $v) $b .= '<a href="?t=' . $t . ($k !== '' ? '&amp;f=' . $k : '') . '"' . ($k === $f ? ' class="on"' : '') . '>' . h($v[0]) . '</a>';
$b .= '</div><form method="post" id="list">' . $csrf . '<input type="hidden" name="back" value="t=' . $t . ($f !== '' ? '&amp;f=' . $f : '') . '"><div class="bar sticky"><label class="c"><input type="checkbox" id="all"> 全選</label><span id="n">已選 0 家</span><input name="note" placeholder="審核備註（選填）" aria-label="審核備註"><button name="do" value="approved" class="ok">通過並公開</button><button name="do" value="rejected" class="no">退回</button><button name="do" value="pending">改回待審核</button><button name="do" value="geo_accept">採用座標建議</button></div>'
  . '<table><tr><th><th>店家<th>縣市・地址<th>電話<th>注意事項</tr>';
$n = 0; $plain = (int)$db->query('SELECT COUNT(*) FROM shops s WHERE ' . PLAIN_PRIVATE)->fetchColumn();
if ($plain && data_key_ready() && !empty($_SESSION['otp'])) $b = '<form method="post" class="msg">' . $csrf . '有 ' . $plain . ' 支不公開的手機還沒加密。加密後要輸入驗證碼才看得到完整號碼。 <button name="do" value="phone_encrypt" class="ok">現在加密</button></form>' . $b;
foreach ($db->query("SELECT s.*, (SELECT COUNT(*) FROM shop_suggestions x WHERE x.shop_id = s.id AND x.status = 'open') nd FROM shops s WHERE " . $T[$t][1] . ' AND ' . $F[$f][1] . ' ORDER BY s.city, s.seq') as $s) {
  $n++; $w = []; $pv = ''; try { $pv = private_phone($db, (int)$s['id']); } catch (Throwable $e) { $pv = '（打不開）'; } if ($pv === '' && !$s['phone_public']) $pv = $s['phone'];
  if ($s['review_lock'] !== '') $w[] = '<span class="tag rejected">鎖住</span>';
  if ($s['geo_text'] === '') $w[] = '<span class="tag">缺座標</span>';
  if ($s['phone'] === '' && $pv === '') $w[] = '<span class="tag">沒電話</span>';
  if ($pv !== '' || is_mobile($s['phone'])) $w[] = '<span class="tag">手機' . ($s['phone_public'] ? '・公開' : '・不公開') . '</span>';
  if (in_array($s['confidence'], ['中', 'medium'], true)) $w[] = '<span class="tag">信心中</span>';
  if ($s['nd']) $w[] = '<span class="tag pending">' . (int)$s['nd'] . ' 項要選</span>';
  $b .= '<tr><td><input type="checkbox" name="ids[]" value="' . (int)$s['id'] . '" aria-label="選取 ' . h($s['name']) . '"' . ($s['review_lock'] !== '' ? ' data-lock="1"' : '') . '><td><a href="?shop=' . (int)$s['id'] . '">' . h($s['name']) . '</a><br><small>' . h($s['type']) . ($t === 'all' ? '｜' . h($LABEL[$s['review_status']]) : '') . '</small><td>' . h($s['address'] !== '' ? $s['address'] : $s['city']) . '<td>' . h($pv !== '' ? mask_phone($pv) : $s['phone']) . '<td>' . implode(' ', $w) . '</tr>';
}
page('店家審核', $b . '</table></form>' . ($n ? '' : '<p>這個分類沒有店家。</p>'));
