<?php
// 毛哥說 LINE 官方帳號 webhook：使用者傳訊息 → 查杉玉錄資料 → 用 Reply API 回覆
//
// 網址：https://www.sakego.com.tw/api/line/webhook （填到 LINE Developers → Messaging API → Webhook URL）
// 金鑰：Channel Secret 與 Channel Access Token 存在 GitHub Secrets（LINE_CHANNEL_SECRET、LINE_CHANNEL_ACCESS_TOKEN），
//       部署時才寫進主機的 _data/line-secrets.php（.htaccess 禁止讀取；不進 repo、不進建置檔）
// 隱私：不寫任何 log；使用者座標只用來算距離，不儲存、不快取；不使用 LINE userId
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
function quick(): array {
  $m = fn($label, $text) => ['type' => 'action', 'action' => ['type' => 'message', 'label' => $label, 'text' => $text]];
  return ['items' => [
    ['type' => 'action', 'action' => ['type' => 'location', 'label' => '📍 找附近店家']],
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
  return "嗨，我是毛哥說小幫手 🍶 你可以問我：\n・「排名」看本月熱門清酒\n・「薑母鴨配什麼」查配餐\n・直接打酒名，例如「十四代」「新政」\n・「新手第一支」「送禮」\n・「哪裡買」或傳送位置，找附近的日本酒店家\n\n杉玉錄👉 {$SITE}\n專欄👉 {$SITE}guide/";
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
    curl_exec($c); curl_close($c);
  } else {
    @file_get_contents($url, false, stream_context_create(['http' => ['method' => 'POST', 'header' => implode("\r\n", $headers), 'content' => $payload, 'timeout' => 8, 'ignore_errors' => true]]));
  }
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
    if (($m['type'] ?? '') === 'text' && is_string($m['text'] ?? null)) $text = reply($m['text'], $inGroup);
    elseif (($m['type'] ?? '') === 'location' && is_numeric($m['latitude'] ?? null) && is_numeric($m['longitude'] ?? null)) $text = nearReply((float)$m['latitude'], (float)$m['longitude']);
    else continue;
  } catch (Throwable $e) {
    $text = $inGroup ? null : '毛哥這邊暫時查不到資料，等一下再試一次 🙏';
  }
  if ($text === null && !$inGroup && ($m['type'] ?? '') === 'text') $text = '毛哥這邊暫時查不到資料，等一下再試一次 🙏';
  if ($text !== null) lineReply($ev['replyToken'], $text, $token, $base);
}
