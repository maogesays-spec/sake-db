<?php
// 前台表單的接收端。GET：表單是否開放與 reCAPTCHA 網站金鑰（公開資料）；POST（JSON）：送出表單
// 任何錯誤都只回簡短訊息，不透露系統資訊
declare(strict_types=1);
ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex, nofollow');
header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'");
require dirname(__DIR__) . '/inc/inbox.php';

function out(int $code, array $x): void { http_response_code($code); echo json_encode($x, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); exit; }
$SORRY = '目前無法送出，請稍後再試，或改用 Email 聯絡我們。';
$m = $_SERVER['REQUEST_METHOD'] ?? 'GET'; $ready = form_ready();
if ($m === 'GET' || $m === 'HEAD') out(200, $ready ? ['ready' => true, 'siteKey' => (string)app_config()['recaptcha_site_key']] : ['ready' => false]);
if ($m !== 'POST') { header('Allow: GET, POST'); out(405, ['error' => '不支援這個方式。']); }
// 只接受本站頁面送出的 JSON
$host = strtolower((string)($_SERVER['HTTP_HOST'] ?? '')); $o = parse_url((string)($_SERVER['HTTP_ORIGIN'] ?? ''));
if (!is_array($o) || $host === '' || strtolower(($o['host'] ?? '') . (isset($o['port']) ? ':' . $o['port'] : '')) !== $host) out(403, ['error' => $SORRY]);
if (stripos((string)($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json') !== 0) out(415, ['error' => $SORRY]);
if (!$ready) out(503, ['error' => $SORRY]);
$raw = (string)file_get_contents('php://input', false, null, 0, 30001);
$x = strlen($raw) <= 30000 ? json_decode($raw, true, 8) : null;
if (!is_array($x)) out(400, ['error' => $SORRY]);

$join = ($x['form'] ?? '') === 'join'; // 店家刊登申請；其他都是一般聯絡
[$err, $kind, $topic, $data] = $join ? read_join($x) : read_contact($x);
if ($err !== '') out(422, ['error' => $err]);
try {
  $db = app_db(); $db->exec(MSG_SQL);
  if (!rate_ok($db, visitor_ip($_SERVER))) out(429, ['error' => '送出次數太多，請一小時後再試，或改用 Email 聯絡我們。']);
  if (clean_text($x['website'] ?? '') !== '') [$chk, $score] = ['trap', null]; // 訪客看不到的欄位：有填就是自動程式
  else {
    $token = is_string($x['token'] ?? null) && strlen($x['token']) <= 8000 ? $x['token'] : '';
    if ($token === '') out(400, ['error' => '安全驗證沒有載入。請關閉阻擋廣告的程式再試，或改用 Email 聯絡我們。']);
    [$chk, $score] = captcha_check($token, $join ? 'join' : 'contact', (string)strtok($host, ':'));
    if ($chk === 'bad') out(400, ['error' => '安全驗證已過期，請再按一次送出。']);
  }
  $id = msg_store($db, $kind, $topic, $data, source_page($x['source'] ?? ''), $chk, $score);
} catch (Throwable $e) { error_log('sakego form: ' . get_class($e)); out(503, ['error' => $SORRY]); }
// 先回覆訪客，再寄通知信；寄信失敗不影響已收到的訊息
echo '{"ok":true}';
if (function_exists('litespeed_finish_request')) litespeed_finish_request(); elseif (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
if ($chk === 'ok' || $chk === 'down') { try { msg_notify($db, $id, $kind); } catch (Throwable $e) { error_log('sakego form: notify ' . get_class($e)); } }
