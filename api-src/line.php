<?php
// 毛哥說 LINE 官方帳號 webhook：使用者傳訊息 → 查杉玉錄資料 → 用 Reply API 回覆
//
// 網址：https://www.sakego.com.tw/api/line/webhook （填到 LINE Developers → Messaging API → Webhook URL）
// 金鑰：Channel Secret 與 Channel Access Token 存在 GitHub Secrets（LINE_CHANNEL_SECRET、LINE_CHANNEL_ACCESS_TOKEN），
//       部署時才寫進主機的 _data/line-secrets.php（.htaccess 禁止讀取；不進 repo、不進建置檔）
// 隱私：使用者座標只用來算距離，不儲存、不快取、不寫 log。
//       拍酒標辨識與「問毛哥」AI 只存 LINE 帳號的雜湊（看不出原本帳號）；問毛哥 AI 打開時才記錄問題原文（90 天後自動刪除）
// 查詢：直接呼叫 lib.php 的查詢程式（主機內部，不經網路、不需要 API 金鑰）
// 相容 PHP 7.4 以上
declare(strict_types=1);
require __DIR__ . '/lib.php';

const NEAR_KM = 30; // 傳位置時，只列這個距離內的店家
const WARN = '禁止酒駕　飲酒過量，有害健康　未滿十八歲禁止飲酒';

// ---- 1. 驗證 LINE 簽章 ----
$secretsFile = __DIR__ . '/_data/line-secrets.php';
$S = is_file($secretsFile) ? (require $secretsFile) : [];
$secret = (string)($S['secret'] ?? '');
$token = (string)($S['token'] ?? '');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { http_response_code(405); header('Allow: POST'); exit; }
if ($secret === '' || $token === '') { http_response_code(503); exit; } // 主機還沒設定金鑰
$raw = (string)file_get_contents('php://input', false, null, 0, 1048576);
$sig = (string)($_SERVER['HTTP_X_LINE_SIGNATURE'] ?? '');
if ($sig === '' || !hash_equals(base64_encode(hash_hmac('sha256', $raw, $secret, true)), $sig)) { http_response_code(401); exit; }

// ---- 2. 立刻回 200（LINE 要求快速回應），之後再查資料、回覆 ----
http_response_code(200);
header('Content-Type: application/json');
echo '{}';
if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
else { header('Content-Length: 2'); header('Connection: close'); @ob_end_flush(); @flush(); }
ignore_user_abort(true);
set_time_limit(20);

$body = json_decode($raw, true);
if (!is_array($body) || !isset($body['events']) || !is_array($body['events'])) exit;

$inc = dirname(__DIR__) . '/inc/';
if (is_file($inc . 'db.php') && is_file($inc . 'source.php')) { require $inc . 'source.php'; $D = load_data(); } // 店家讀資料庫；沒有設定檔或資料庫故障時用內建資料
else $D = require __DIR__ . '/_data/data.php'; // 上傳到一半、檔案還沒到齊時照舊
$SITE = $D['site'];

// 主機內部查詢：回傳結果陣列；查不到或出錯回 null
function api(string $path, array $get = []): ?array {
  $_GET = $get;
  try { api_route(explode('/', $path)); }
  catch (ApiResult $r) { return $r->status === 200 ? $r->body : null; }
  catch (Throwable $e) { return null; }
  return null;
}
function has(string $t, string $re): bool { return (bool)preg_match('/' . $re . '/iu', $t); }
function guideUrl(array $prefer): string {
  global $D, $SITE;
  foreach ($prefer as $slug) if (isset($D['guides'][$slug])) return $SITE . 'guide/' . $slug . '/';
  return $SITE . 'guide/';
}
function bname(array $b): string { return $b['name_zh'] !== '' ? $b['name_zh'] : $b['name_ja']; }
function where(array $b): string {
  $w = [];
  if (!empty($b['brewery'])) $w[] = $b['brewery']['name_zh'] ?: $b['brewery']['name_ja'];
  if (!empty($b['prefecture'])) $w[] = $b['prefecture']['name_zh'] ?: $b['prefecture']['name_ja'];
  return implode('・', $w);
}
function shopLine(array $s, int $i): string {
  $l = ($i + 1) . '. ' . $s['name'] . (!empty($s['sponsored']) ? '（贊助）' : '');
  $meta = array_filter([$s['type'] ?? '', $s['city'] ?? '']);
  if ($meta) $l .= "\n" . implode('・', $meta);
  if (!empty($s['address'])) $l .= "\n地址：" . $s['address'];
  if (!empty($s['phone'])) $l .= "\n電話：" . $s['phone'];
  return $l;
}
// 快速回覆按鈕（LINE 對話框下方）
// 掃條碼查酒：用手機內建瀏覽器開（LINE 內建瀏覽器有些手機不能用相機）
function scanOn(): bool { return ($GLOBALS['D']['scan'] ?? true) !== false; } // 後台「網站設定」的掃條碼開關
function scanUrl(string $jan = ''): string { global $SITE; return $SITE . 'scan/?' . ($jan !== '' ? 'jan=' . $jan . '&' : '') . 'openExternalBrowser=1'; }
// JAN 條碼（EAN-8、UPC-A、EAN-13）：位數與檢查碼
function janValid(string $v): bool {
  if (!preg_match('/^(\d{8}|\d{12}|\d{13})$/', $v)) return false;
  $d = array_map('intval', str_split($v)); $c = array_pop($d); $t = 0;
  foreach (array_reverse($d) as $i => $x) $t += $x * ($i % 2 ? 1 : 3);
  return (10 - $t % 10) % 10 === $c;
}
function janReply(string $jan): string {
  global $D;
  $alt = strlen($jan) === 13 && $jan[0] === '0' ? substr($jan, 1) : (strlen($jan) === 12 ? '0' . $jan : '');
  foreach ($D['brands'] as $id => $b) foreach ($b['sakes'] ?? [] as $s) {
    if (($s['jan'] ?? null) !== $jan && ($alt === '' || ($s['jan'] ?? null) !== $alt)) continue;
    $nm = bname(['name_zh' => $b['zh'] ?? '', 'name_ja' => $b['ja'] ?? '']); $name = (string)$s['name'];
    $title = mb_strpos($name, $nm) === 0 || mb_strpos($name, (string)($b['ja'] ?? '')) === 0 ? $name : $nm . ' ' . $name;
    $info = array_filter([(string)($s['grade'] ?? ''), ($s['polish'] ?? null) !== null ? '精米步合 ' . $s['polish'] . '%' : '', ($s['abv'] ?? null) !== null ? '酒精度 ' . $s['abv'] . '%' : '', ($s['score'] ?? null) !== null ? '毛哥評分 ' . $s['score'] : ''], 'strlen');
    return "🍶 找到了：{$title}" . ($info ? "
" . implode('・', $info) : '') . (!empty($s['summary']) ? "
" . $s['summary'] : '') . "

酒款介紹👉 " . url('sake', $s['id']) . "
銘柄介紹與哪裡買👉 " . url('brand', (int)$id);
  }
  return "📷 條碼 {$jan}：杉玉錄還沒收錄這支酒款。

直接打酒名可以查銘柄介紹、排名和哪裡買，例如「十四代」「新政」。
掃條碼查酒👉 " . scanUrl($jan);
}
function quick(): array {
  $m = fn($label, $text) => ['type' => 'action', 'action' => ['type' => 'message', 'label' => $label, 'text' => $text]];
  return ['items' => [
    ['type' => 'action', 'action' => ['type' => 'location', 'label' => '📍 找附近店家']],
    ...(scanOn() ? [['type' => 'action', 'action' => ['type' => 'uri', 'label' => '📷 掃條碼查酒', 'uri' => scanUrl()]]] : []),
    ...(labelOn() !== null ? [['type' => 'action', 'action' => ['type' => 'camera', 'label' => '📸 拍酒標']]] : []),
    $m('🏆 排名', '排名'), $m('🔰 新手第一支', '新手第一支'), $m('🎁 送禮', '送禮'), $m('🍲 薑母鴨配什麼', '薑母鴨配什麼'),
  ]];
}

// ---- 3. 依訊息內容組回覆 ----
function brandReply(array $b, bool $buy): string {
  global $SITE;
  $d = api('brands/' . $b['id']);
  $x = $d['results'][0] ?? $b;
  $t = '🍶 ' . bname($x) . ($x['name_ja'] !== bname($x) ? '（' . $x['name_ja'] . '）' : '');
  if (where($x) !== '') $t .= "\n" . where($x);
  if (!empty($x['rank'])) $t .= "\n全國人氣第 " . $x['rank'] . ' 名（' . number_format((float)$x['score'], 2) . ' 分）';
  elseif (!empty($x['area_rank'])) $t .= "\n縣內人氣第 " . $x['area_rank'] . ' 名';
  if (!empty($x['flavor_tags'])) $t .= "\n風味：" . implode('、', array_slice($x['flavor_tags'], 0, 5));
  if (!empty($x['tw_price_band'])) $t .= "\n台灣參考價格帶：" . $x['tw_price_band'] . '（僅供參考，以店家為準）';
  if (!empty($x['tw_availability'])) $t .= "\n台灣入手難度：" . $x['tw_availability'];
  $shops = array_slice($x['where_to_buy_tw'] ?? [], 0, 3);
  if ($shops) {
    $t .= "\n\n杉玉錄收錄的台灣店家：\n" . implode("\n\n", array_map('shopLine', $shops, array_keys($shops)));
    $t .= "\n\n去之前先打電話確認庫存喔！";
  } elseif ($buy) {
    $t .= "\n\n杉玉錄還沒有收錄販售這支的台灣店家。台灣不能網路賣酒，可以到清酒專賣店或百貨酒區問問，先打電話確認庫存。";
  }
  $t .= "\n\n銘柄頁👉 " . $x['url'];
  if (!empty($x['related_guides'][0])) $t .= "\n相關專欄👉 " . $x['related_guides'][0]['url'];
  return $t;
}
function reply(string $text, bool $inGroup): ?string {
  global $SITE;
  $t = trim(mb_substr($text, 0, 120, 'UTF-8'));
  if ($t === '') return null;
  // 條碼數字（例 4901234567894，可含空格或 -）
  $digits = (string)preg_replace('/[\s\-－]/u', '', $t);
  if (scanOn() && preg_match('/^\d{8,14}$/', $digits)) { if (janValid($digits)) return janReply($digits); if ($inGroup) return null; return "這串數字不像酒瓶上的條碼 🤔 請再對一次條碼下方的數字（通常是 13 位數），或直接用相機掃：\n" . scanUrl(); }
  if (has($t, '掃條碼|掃碼|條碼|掃描|scan|barcode') && !scanOn()) return "📷 掃條碼查酒暫停中，調整好會再開放。\n\n想查一支酒，直接打酒名就可以，例如「十四代」「新政」。";
  if (has($t, '掃條碼|掃碼|條碼|掃描|scan|barcode')) return "📷 掃條碼查酒：在店裡拿起一瓶酒，用手機相機掃酒瓶背面的條碼，就能看到毛哥說的評價。\n\n👉 " . scanUrl() . "\n\n也可以直接把條碼下方的數字傳給我。";
  $buy = has($t, '哪裡買|哪買|在哪買|買酒|買得到|哪裡有賣|去哪買|店家|門市|酒行|酒舖');
  // 新手（先於「排名」：避免「第一支」被當成「第一名」）
  if (has($t, '新手|入門|第一支|初學|第一次喝|沒喝過')) {
    return "🔰 新手第一支，毛哥建議：\n・先挑果香明顯、酸甜平衡的：仙禽、AKABU、鳳凰美田\n・冰的喝最容易入口\n・先在餐廳或專賣店單杯試喝，確認喜歡果香型還是米香型，再買整支回家，不用一開始就買最貴的\n\n選酒指南👉 " . guideUrl(['beginner-sake-guide', 'best-sake-2026']);
  }
  if (has($t, '送禮|禮物|伴手禮|送人|送長輩|送老闆|送朋友|送客戶')) {
    return "🎁 送禮選清酒，毛哥建議：\n・名氣優先：十四代、新政，收到的人幾乎都聽過\n・預算或庫存卡關：而今、冩樂、作，懂酒的人會點頭\n・記得附上保存方式：冷藏，開瓶後盡快喝完\n\n送禮指南👉 " . guideUrl(['sake-gift-guide', 'best-sake-2026']);
  }
  // 「十四代哪裡買」：先找銘柄，列出收錄的店家
  if ($buy) {
    $q = trim((string)preg_replace('/哪裡買|哪買|在哪買|買酒|買得到|哪裡有賣|去哪買|店家|門市|酒行|酒舖|台灣|請問|嗎|呢|[?？!！。，,\s]/u', '', $t));
    $s = $q !== '' ? api('brands/search', ['q' => $q, 'limit' => '1']) : null;
    $b = $s['results'][0] ?? null;
    if ($b && ($b['match'] ?? 0) >= 50) return brandReply($b, true);
    return "🛒 台灣法規不允許網路販售酒類，清酒要在實體通路買：清酒專賣店、百貨公司酒區，或有清酒單的餐廳。出發前先打電話確認庫存。\n\n📍 點下方「找附近店家」傳送你的位置，幫你找附近的日本酒店家。\n\n台灣店家列表👉 {$SITE}shops/";
  }
  if (has($t, '排名|排行|第一名|第一|熱門|人氣|推薦榜|前十|前五|top|最好喝|最紅')) {
    $r = api('ranking', ['limit' => '5']);
    if (!$r || !$r['results']) return null;
    $ym = preg_match('/^(\d{4})-?(\d{2})$/', (string)$r['month'], $m) ? $m[1] . ' 年 ' . (int)$m[2] . ' 月' : '';
    $lines = [];
    foreach ($r['results'] as $x) $lines[] = $x['rank'] . '. ' . bname($x) . '｜' . where($x) . '　' . number_format((float)$x['score'], 2);
    return "🏆 全國人氣前 5 名" . ($ym ? "（{$ym}）" : '') . "\n" . implode("\n", $lines) . "\n\n依 Sakenowa 使用者打卡與評價統計，每月更新。\n完整排名👉 {$SITE}ranking/" . (isset($GLOBALS['D']['guides']['best-sake-2026']) ? "\n推薦榜解說👉 {$SITE}guide/best-sake-2026/" : '');
  }
  // 配餐：含食物名稱，或「配什麼／配餐／搭」
  $askPair = has($t, '配什麼|配餐|搭什麼|搭配|適合配|配啥');
  $p = api('pairing', ['food' => mb_substr($t, 0, 30, 'UTF-8')]);
  // 確認訊息裡真的有這道菜（API 也會把「酒」這種短字比對到「燒酒雞」）
  $hitFood = false;
  if ($p && $p['matched']) { $ft = fold($t); foreach ($GLOBALS['D']['pairing'] as $pp) if ($pp['name'] === $p['matched']) foreach ($pp['keys'] as $k) if ($k !== '' && strpos($ft, $k) !== false) $hitFood = true; }
  if ($hitFood) {
    $ex = array_slice($p['examples'], 0, 3);
    $out = '🍲 ' . $p['matched'] . " 配清酒\n" . $p['principle'] . "\n\n風格：" . $p['body'] . "\n酸度：" . $p['acidity'] . "\n溫度：" . $p['temperature'];
    if ($ex) $out .= "\n\n可以試試：\n" . implode("\n", array_map(fn($b) => '・' . bname($b) . ' ' . $b['url'], $ex));
    return $out;
  }
  if ($askPair && $p) return "🍽 配餐通則：" . $p['principle'] . "\n\n告訴我菜名會更準，例如「薑母鴨配什麼」「麻辣鍋配什麼」「壽司配什麼」。";
  // 銘柄
  $intro = has($t, '介紹|這支|是什麼|怎麼樣|好喝嗎|好不好喝');
  $q = trim((string)preg_replace('/介紹|這支|是什麼|怎麼樣|好喝嗎|好不好喝|請問|一下|嗎|呢|[?？!！。，,\s]/u', '', $t));
  if ($q !== '' && mb_strlen($q, 'UTF-8') <= 20) {
    $s = api('brands/search', ['q' => $q, 'limit' => '1']);
    $b = $s['results'][0] ?? null;
    $long = mb_strlen($q, 'UTF-8') >= 2; // 只打一個字（例如「酒」）時，只接受完全相同的銘柄名
    if ($b && (($b['match'] ?? 0) === 100 || ($long && (($b['match'] ?? 0) >= 50 || ($intro && empty($s['fuzzy'])))))) return brandReply($b, false);
    if ($intro) return "杉玉錄還沒有這支，換個名字試試（中文、日文都可以），或打「排名」看熱門清酒。";
  }
  if ($inGroup) return null; // 群組裡聽不懂的話不回，避免洗版
  if (askUsable() && preg_match('/^問毛哥[?？!！]?$/u', $t)) return "🍶 想問什麼直接打字問我，例如：\n・「吃滷味要配什麼清酒」\n・「十四代好喝嗎」\n・「新手第一支買什麼」\n\n毛哥會先查杉玉錄的資料再回答你（AI 回答，測試中）。";
  return "嗨，我是毛哥說小幫手 🍶 你可以問我：\n" . (askUsable() ? "・直接問問題，例如「吃滷味要配什麼清酒」（AI 回答，測試中）\n" : '') . "・「排名」看本月熱門清酒\n・「薑母鴨配什麼」查配餐\n・直接打酒名，例如「十四代」「新政」\n・「新手第一支」「送禮」\n・「哪裡買」或傳送位置，找附近的日本酒店家\n" . (scanOn() ? "・「掃條碼」或直接傳條碼數字，查毛哥評過的酒\n" : '') . (labelOn() !== null ? "・傳酒標照片，AI 幫你認銘柄（測試中）\n" : '') . "\n杉玉錄👉 {$SITE}\n專欄👉 {$SITE}guide/";
}
function nearReply(float $lat, float $lng): string {
  global $SITE;
  $r = api('shops/nearby', ['lat' => sprintf('%.6f', $lat), 'lng' => sprintf('%.6f', $lng), 'limit' => '3']);
  // 只列 NEAR_KM 公里內的店家：太遠的不算「附近」（贊助店家也一樣）
  $rows = array_values(array_filter($r['results'] ?? [], fn($s) => (float)$s['distance_km'] <= NEAR_KM));
  if (!$rows) {
    $cities = [];
    foreach ($GLOBALS['D']['shopsGeo'] as $s) if (!empty($s['city'])) $cities[$s['city']] = ($cities[$s['city']] ?? 0) + 1;
    arsort($cities);
    $cov = $cities ? '目前收錄的店家集中在' . implode('、', array_slice(array_keys($cities), 0, 3)) . '，其他縣市陸續增加中。' : '';
    return "📍 你附近 " . NEAR_KM . " 公里內還沒有杉玉錄收錄的日本酒店家。{$cov}\n\n可以先到清酒專賣店或百貨公司酒區看看，出發前先打電話確認庫存。\n\n全部台灣店家👉 {$SITE}shops/\n知道好店？歡迎推薦店家登錄👉 {$SITE}join/";
  }
  $lines = [];
  foreach ($rows as $i => $s) {
    $d = (float)$s['distance_km'];
    $l = shopLine($s, $i) . "\n距離：" . ($d < 1 ? (round($d * 100) * 10) . ' 公尺' : number_format($d, $d < 10 ? 1 : 0) . ' 公里');
    $l .= "\n地圖：" . $s['map_url'];
    $lines[] = $l;
  }
  return "📍 離你最近的日本酒店家：\n\n" . implode("\n\n", $lines) . "\n\n去之前先打電話確認營業時間與庫存喔！\n全部台灣店家👉 {$SITE}shops/";
}

// ---- 4. 用 Reply API 回覆（每則結尾加法定警語）----
function lineReply(string $replyToken, string $text, string $token, string $base): void {
  $text = mb_substr($text, 0, 4800, 'UTF-8') . "\n\n" . WARN;
  $payload = json_encode(['replyToken' => $replyToken, 'messages' => [['type' => 'text', 'text' => $text, 'quickReply' => quick()]]], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
  $headers = ['Content-Type: application/json', 'Authorization: Bearer ' . $token];
  $url = $base . '/v2/bot/message/reply';
  if (function_exists('curl_init')) {
    $c = curl_init($url);
    curl_setopt_array($c, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $payload, CURLOPT_HTTPHEADER => $headers, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8, CURLOPT_CONNECTTIMEOUT => 4]);
    curl_exec($c); unset($c);
  } else {
    @file_get_contents($url, false, stream_context_create(['http' => ['method' => 'POST', 'header' => implode("\r\n", $headers), 'content' => $payload, 'timeout' => 8, 'ignore_errors' => true]]));
  }
}
// ---- 5. 拍酒標辨識（後台打開才會運作；照片不存檔）----
function labelOn(): ?PDO {
  global $inc; static $r = false; if ($r !== false) return $r;
  if (!is_file($inc . 'label.php')) return $r = null;
  try { require_once $inc . 'label.php'; $db = app_db(); return $r = label_ready($db)['ok'] ? $db : null; } catch (Throwable $e) { return $r = null; }
}
function lineImage(string $id, string $token, string $dataBase): string {
  if (!preg_match('/^\d{1,30}$/', $id) || !function_exists('curl_init')) return '';
  $c = curl_init($dataBase . '/v2/bot/message/' . $id . '/content');
  curl_setopt_array($c, [CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token], CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15, CURLOPT_CONNECTTIMEOUT => 4, CURLOPT_MAXFILESIZE => LABEL_MAX_BYTES]);
  $b = curl_exec($c); $ok = curl_getinfo($c, CURLINFO_RESPONSE_CODE) === 200; unset($c);
  return $ok && is_string($b) && strlen($b) <= LABEL_MAX_BYTES ? $b : '';
}
function labelReply(PDO $db, string $userId, string $bytes): string {
  global $SITE, $D;
  if ($bytes === '') return '這張照片太大或讀不到，請再傳一次（4 MB 以內）。';
  $r = label_run($db, label_who('line', $userId), $bytes, 'line');
  if (!$r['ok']) return $r['error'];
  $x = $r['read'];
  if ($x['kind'] === 'other') return $x['product'] !== ''
    ? "🤔 AI 看到：{$x['product']}\n拍酒標辨識只收日本酒、Craft Sake、梅酒、燒酎和泡盛，這張不在範圍內，不扣你的辨識次數。"
    : "🤔 這張讀不到酒標。\n對準酒瓶正面的酒標再拍一次（不扣你的辨識次數），或直接打酒名查詢。";
  $kinds = ['craft_sake' => 'Craft Sake', 'liqueur' => '梅酒・利口酒', 'shochu' => '燒酎・泡盛'];
  $seen = implode('・', array_filter([!empty($x['guessed']) ? $x['brand'] . '（酒標是羅馬拼音，AI 推測的寫法）' : $x['brand'], $x['brewery'], $x['grade']], 'strlen'));
  if ($seen === '') $seen = $x['product'] !== '' ? $x['product'] : '（看不清楚）';
  if (isset($kinds[$x['kind']])) $seen .= '（' . $kinds[$x['kind']] . '）';
  $own = array_values(array_filter($r['matches'], function ($m) { return $m['byBrand']; }));
  $same = array_values(array_filter($r['matches'], function ($m) { return !$m['byBrand']; }));
  $fmt = function (array $a): string { $o = []; foreach ($a as $i => $m) $o[] = ($i + 1) . '. ' . ($m['zh'] !== '' ? $m['zh'] : $m['ja']) . '｜' . $m['brewery'] . '・' . $m['area'] . "\n" . url('brand', (int)$m['id']); return implode("\n", $o); };
  $t = "📸 AI 讀到：{$seen}";
  // 命中酒款：直接給酒款頁（網站資料還沒更新到這支時，退回銘柄頁）
  $sk = null; if (!empty($r['sake'])) foreach ($D['brands'][$r['sake']['brandId']]['sakes'] ?? [] as $s0) if ($s0['id'] === $r['sake']['id']) $sk = $s0;
  if ($sk) {
    $bn = $D['brands'][$r['sake']['brandId']]; $nm = bname(['name_zh' => $bn['zh'] ?? '', 'name_ja' => $bn['ja'] ?? '']);
    $info = array_filter([(string)($sk['grade'] ?? ''), ($sk['polish'] ?? null) !== null ? '精米步合 ' . $sk['polish'] . '%' : '', ($sk['abv'] ?? null) !== null ? '酒精度 ' . $sk['abv'] . '%' : ''], 'strlen');
    return "🍶 找到了：{$nm} {$sk['name']}" . ($info ? "\n" . implode('・', $info) : '') . (!empty($sk['summary']) ? "\n" . $sk['summary'] : '')
      . "\n\n酒款介紹👉 " . url('sake', $sk['id']) . "\n有賣這個銘柄的店家👉 " . url('brand', (int)$r['sake']['brandId']) . "\n\nAI 辨識可能有誤，請以酒標為準。";
  }
  // 中低信心：列候選讓使用者點（附酒造、銘柄、商品名），不硬猜單一答案
  $cs = []; foreach ($r['cands'] ?? [] as $c) foreach ($D['brands'][(int)$c['brandId']]['sakes'] ?? [] as $s0) if ($s0['id'] === $c['id']) $cs[] = $c;
  if ($cs) {
    $o = []; foreach ($cs as $i => $c) $o[] = ($i + 1) . '. ' . $c['brewery'] . '｜' . $c['brand'] . '｜' . $c['name'] . (!empty($c['specs']) ? '（' . implode('、', $c['specs']) . '吻合）' : '') . "\n" . url('sake', $c['id']);
    $t .= "\n\n" . (!empty($cs[0]['best']) ? "最可能是這支（酒標上沒讀到精米步合、酒精度可以核對，請確認）：\n" : "可能是這幾支，點你手上那支：\n") . implode("\n", $o);
  }
  if ($own) {
    $t .= "\n\n" . (count($own) > 1 ? "可能是這幾個銘柄：\n" : "對應的銘柄：\n") . $fmt($own);
    // 對不準是哪一支酒款：列出這個銘柄已收錄的酒款讓使用者自己選，不硬猜
    $list = $D['brands'][(int)$own[0]['id']]['sakes'] ?? [];
    if ($list && !$cs) { $o = []; foreach (array_slice($list, 0, 8) as $s0) $o[] = '・' . $s0['name'] . "\n" . url('sake', $s0['id']); $t .= "\n\n分不出是哪一支，這個銘柄已收錄的酒款：\n" . implode("\n", $o); }
    if (!empty($r['drafted'])) $t .= "\n\n這支酒款杉玉錄還沒收錄，已經記下來，整理後會上架。";
    if (!empty($r['needName'])) $t .= "\n\n只讀到銘柄名，分不出是哪一支酒款。再拍一張印有品名的地方：\n① 瓶頸的小標籤（常寫純米、吟釀）\n② 背面的酒標（品名、規格、條碼）\n正面大字多半只有銘柄。背標有條碼的話，也可以直接傳條碼數字。";
  }
  elseif (!$cs && $x['brand'] === '' && ($x['grade'] !== '' || $x['name'] !== '')) $t .= "\n\n只讀到「" . ($x['grade'] !== '' ? $x['grade'] : $x['name']) . "」這類酒的類型，全日本有幾百家都這樣寫，分不出是哪一家。請拍銘柄（通常是直書的漢字，字不一定最大）或背標的製造者。";
  elseif (!$cs) $t .= "\n杉玉錄還沒有收錄這款" . ($kinds[$x['kind']] ?? '') . "。";
  if (empty($r['needName'])) $t .= "\n\n📷 再傳一張背標照片，辨識更準（背標印有製造者、精米步合、酒精度）。";
  if ($same) $t .= "\n\n" . ($own ? "同一間酒造的其他銘柄：\n" : "同一間酒造的日本酒：\n") . $fmt($same);
  if (!$own && !$same && !$cs) $t .= "\n\n可以直接打酒名查詢。\n\n" . $SITE . 'search/' . ($x['brand'] !== '' ? '?q=' . rawurlencode($x['brand']) : '');
  if ($r['matches'] || $cs) $t .= "\n\nAI 辨識可能有誤，請以酒標為準。";
  return $t;
}
// ---- 6. 「問毛哥」AI 問答（後台打開才會運作；優先順序：指定配對 ＞ 關鍵字直回 ＞ AI）----
function askDb(): ?PDO {
  global $inc; static $r = false; if ($r !== false) return $r;
  if (!is_file($inc . 'ask.php')) return $r = null;
  try { require_once $inc . 'ask.php'; $db = app_db(); return $r = ask_on($db) ? $db : null; } catch (Throwable $e) { return $r = null; }
}
function askUsable(): bool { static $r = null; if ($r !== null) return $r; $db = askDb(); return $r = $db !== null && ask_ready($db)['ok']; }
// 給 AI 看的銘柄資料（不含價格：台灣價格資料未建）
function askBrand(int $id): ?array {
  $d = api('brands/' . $id); $x = $d['results'][0] ?? null; if (!$x) return null;
  $maoge = [];
  foreach (array_slice($x['maoge_reviews'] ?? [], 0, 5) as $s) if (($s['score'] ?? null) !== null) $maoge[] = ['sake' => (string)$s['name'], 'grade' => (string)($s['grade'] ?? ''), 'maoge_score' => $s['score']];
  $chart = null;
  if (!empty($x['flavor_chart'])) { $chart = []; foreach ($x['flavor_chart']['labels_zh'] as $k => $zh) $chart[$zh] = round((float)$x['flavor_chart'][$k], 2); }
  return array_filter(['brand_id' => $id, 'name' => bname($x), 'name_ja' => $x['name_ja'], 'brewery_and_prefecture' => where($x),
    'nationwide_rank' => $x['rank'] ?? null, 'popularity_score' => $x['score'] ?? null, 'prefecture_rank' => $x['area_rank'] ?? null,
    'flavor_tags' => array_slice($x['flavor_tags'] ?? [], 0, 6), 'flavor_chart_0_to_1' => $chart, 'maoge_reviews' => $maoge,
    'suits_foods' => array_map(fn($p) => $p['food'], $x['pairing'] ?? []), 'description' => mb_substr((string)($x['description'] ?? ''), 0, 160, 'UTF-8'),
    'awards' => array_map(fn($a) => trim(($a['year'] ?? '') . ' ' . $a['competition'] . ' ' . $a['award']), array_slice($x['awards'] ?? [], 0, 3)),
    'taiwan_shops_listed' => count($x['where_to_buy_tw'] ?? [])], fn($v) => $v !== null && $v !== [] && $v !== '');
}
function askTool(string $name, array $in): array {
  global $D;
  if ($name === 'search_brand') {
    $q = mb_substr(trim((string)($in['name'] ?? '')), 0, 30, 'UTF-8');
    $s = $q !== '' ? api('brands/search', ['q' => $q, 'limit' => '3']) : null; $o = [];
    foreach ($s['results'] ?? [] as $b) if (($b['match'] ?? 0) >= 50 && count($o) < 2 && ($x = askBrand((int)$b['id']))) $o[] = $x;
    return ['data' => $o ? ['results' => $o] : ['results' => [], 'note' => '杉玉錄查不到這支'], 'ids' => array_column($o, 'brand_id')];
  }
  if ($name === 'find_by_style') {
    $f = ['fruity_acidic' => fn($c) => $c['f1'] + $c['f6'] - $c['f3'], 'floral_aromatic' => fn($c) => 2 * $c['f1'] - $c['f4'], 'light_dry' => fn($c) => $c['f5'] + $c['f6'] - $c['f2'],
      'rich_umami' => fn($c) => $c['f3'] + $c['f2'] - $c['f6'], 'mellow_mild' => fn($c) => $c['f4'] + $c['f2'] - $c['f1']][(string)($in['style'] ?? '')] ?? null;
    if (!$f) return ['data' => ['results' => [], 'note' => '沒有這種風格'], 'ids' => []];
    $c = [];
    foreach ($D['brands'] as $id => $b) if (!empty($b['chart']) && ($b['rank'] ?? 999) <= 200) $c[] = [$id, $f($b['chart']) - $b['rank'] * 0.002, $b['brewery']];
    usort($c, fn($a, $b) => $b[1] <=> $a[1]);
    $o = []; $brew = [];
    foreach ($c as [$id, , $w]) { if (isset($brew[$w])) continue; $brew[$w] = 1; if ($x = askBrand((int)$id)) $o[] = $x; if (count($o) >= 5) break; }
    return ['data' => ['results' => $o], 'ids' => array_column($o, 'brand_id')];
  }
  if ($name === 'pairing') {
    $p = api('pairing', ['food' => mb_substr((string)($in['food'] ?? ''), 0, 30, 'UTF-8')]);
    if (!$p) return ['data' => ['note' => '查不到'], 'ids' => []];
    $o = []; foreach (array_slice($p['examples'] ?? [], 0, 4) as $e) if ($x = askBrand((int)$e['id'])) $o[] = $x;
    return ['data' => ['matched_food' => $p['matched'], 'principle' => $p['principle'], 'body' => $p['body'], 'acidity' => $p['acidity'], 'temperature' => $p['temperature'], 'suggested_brands' => $o], 'ids' => array_column($o, 'brand_id')];
  }
  if ($name === 'ranking') {
    $r = api('ranking', ['limit' => '10']); $o = [];
    foreach ($r['results'] ?? [] as $x) $o[] = ['brand_id' => $x['id'], 'rank' => $x['rank'], 'name' => bname($x), 'brewery_and_prefecture' => where($x), 'popularity_score' => $x['score']];
    return ['data' => ['month' => $r['month'] ?? '', 'results' => $o], 'ids' => array_column($o, 'brand_id')];
  }
  return ['data' => ['note' => '沒有這個工具'], 'ids' => []];
}
// 精確的關鍵字（快速回覆按鈕、條碼、單一指令、只打酒名、「○○配什麼」）直接用現有回覆，不呼叫 AI
function askKeyword(string $t): bool {
  $n = (string)preg_replace('/[\s?？!！。，,~～]+/u', '', $t);
  if (preg_match('/^\d{8,14}$/', (string)preg_replace('/[\-－]/u', '', $n))) return true;
  if (in_array(mb_strtolower($n, 'UTF-8'), ['排名', '排行', '排行榜', '人氣排名', '熱門', '新手', '新手第一支', '入門', '送禮', '禮物', '哪裡買', '店家', '找店家', '掃條碼', '掃碼', '條碼', '掃描', '說明', '幫助', 'help', '問毛哥', '你好', '嗨', 'hi', 'hello', '謝謝'], true)) return true;
  if (preg_match('/^(.{1,6}?)(要配什麼|配什麼|配啥)$/u', $n, $m)) { $p = api('pairing', ['food' => $m[1]]); if ($p && $p['matched']) return true; }
  if (mb_strlen($n, 'UTF-8') <= 12) { $s = api('brands/search', ['q' => $n, 'limit' => '1']); if (($s['results'][0]['match'] ?? 0) === 100) return true; }
  return false;
}
// 指定配對（AI 沒開或超過上限時）：固定格式的推薦
function askPinReply(array $pin): ?string {
  $d = api('brands/' . $pin['brand_id']); $x = $d['results'][0] ?? null; if (!$x) return null;
  $why = $pin['note'];
  if ($why === '') $why = trim((!empty($x['rank']) ? '全國人氣第 ' . $x['rank'] . ' 名。' : '') . (!empty($x['flavor_tags']) ? '風味：' . implode('、', array_slice($x['flavor_tags'], 0, 4)) . '。' : ''));
  return ($pin['coop'] ? "【合作推薦】\n" : '') . '🍶 毛哥推薦：' . bname($x) . (where($x) !== '' ? '（' . where($x) . '）' : '') . ($why !== '' ? "\n" . $why : '') . "\n\n👉 " . $x['url'];
}
function lineLoading(string $userId, string $token, string $base): void {
  if (!function_exists('curl_init')) return;
  $c = curl_init($base . '/v2/bot/chat/loading/start');
  curl_setopt_array($c, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode(['chatId' => $userId, 'loadingSeconds' => 30]), CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . $token], CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 3, CURLOPT_CONNECTTIMEOUT => 2]);
  curl_exec($c); unset($c);
}
function askReply(PDO $db, string $userId, string $text, string $token, string $base): ?string {
  $t = trim(mb_substr($text, 0, 300, 'UTF-8'));
  if ($t === '') return null;
  $who = ask_who($userId);
  $pin = ask_pin($db, $t);
  $kw = function () use ($t, $pin): string { return ($pin ? askPinReply($pin) : null) ?? (reply($t, false) ?? '毛哥這邊暫時查不到資料，等一下再試一次 🙏'); };
  if (!$pin && askKeyword($t)) { $r = $kw(); ask_log($db, $who, 'keyword', $t, mb_strlen($r, 'UTF-8')); return $r; }
  $allow = ask_allow($db, $who);
  if ($allow !== '') {
    $r = $kw();
    if ($allow === 'user') $r .= "\n\n（今天的 AI 問答次數用完了，先用快速回覆，明天再來問毛哥）";
    ask_log($db, $who, 'limit', $t, mb_strlen($r, 'UTF-8'), [], $pin['id'] ?? null);
    return $r;
  }
  set_time_limit(70);
  lineLoading($userId, $token, $base);
  require_once $GLOBALS['inc'] . 'ask-ai.php';
  $a = ask_ai_answer($t, ask_settings($db)['model'], label_key(), 'askTool', $pin);
  if (!$a['ok']) { $r = $kw(); ask_log($db, $who, 'error', $t, mb_strlen($r, 'UTF-8'), $a, $pin['id'] ?? null); ask_after($db); return $r; }
  $b = $a['brand_id'] ? ($GLOBALS['D']['brands'][$a['brand_id']] ?? null) : null;
  $r = ($pin && $pin['coop'] ? "【合作推薦】\n" : '') . $a['answer'] . ($b ? "\n\n👉 " . ($b['zh'] !== '' ? $b['zh'] : $b['ja']) . ' ' . url('brand', $a['brand_id']) : '');
  ask_log($db, $who, 'ai', $t, mb_strlen($r, 'UTF-8'), $a, $pin['id'] ?? null);
  ask_after($db);
  return $r;
}
// 測試用：只允許指向本機（正式主機的 line-secrets.php 沒有這個設定）
$base = isset($S['api']) && preg_match('#^http://127\.0\.0\.1:\d{2,5}$#', (string)$S['api']) ? (string)$S['api'] : 'https://api.line.me';

foreach (array_slice($body['events'], 0, 10) as $ev) {
  if (!is_array($ev) || ($ev['type'] ?? '') !== 'message' || empty($ev['replyToken']) || !is_string($ev['replyToken'])) continue;
  if (!empty($ev['deliveryContext']['isRedelivery'])) continue; // 重送的事件 replyToken 已失效
  $m = $ev['message'] ?? [];
  $inGroup = in_array($ev['source']['type'] ?? 'user', ['group', 'room'], true);
  $text = null;
  try {
    if (($m['type'] ?? '') === 'text' && is_string($m['text'] ?? null)) {
      $uid = (string)($ev['source']['userId'] ?? '');
      $text = !$inGroup && $uid !== '' && ($adb = askDb()) !== null ? askReply($adb, $uid, $m['text'], $token, $base) : reply($m['text'], $inGroup);
    }
    elseif (($m['type'] ?? '') === 'image' && !$inGroup && ($ev['source']['userId'] ?? '') !== '' && ($ldb = labelOn()) !== null) {
      set_time_limit(70);
      $text = labelReply($ldb, (string)$ev['source']['userId'], lineImage((string)($m['id'] ?? ''), $token, $base === 'https://api.line.me' ? 'https://api-data.line.me' : $base));
    }
    elseif (($m['type'] ?? '') === 'location' && is_numeric($m['latitude'] ?? null) && is_numeric($m['longitude'] ?? null)) $text = nearReply((float)$m['latitude'], (float)$m['longitude']);
    else continue;
  } catch (Throwable $e) {
    $text = $inGroup ? null : '毛哥這邊暫時查不到資料，等一下再試一次 🙏';
  }
  if ($text === null && !$inGroup && ($m['type'] ?? '') === 'text') $text = '毛哥這邊暫時查不到資料，等一下再試一次 🙏';
  if ($text !== null) lineReply($ev['replyToken'], $text, $token, $base);
}
