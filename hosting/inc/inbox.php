<?php
// 聯絡訊息：資料表、輸入檢查、reCAPTCHA、隱碼、通知信。姓名、聯絡方式、內文、備註一律加密後才寫入資料庫
declare(strict_types=1);
require_once __DIR__ . '/secure.php';
require_once __DIR__ . '/source.php';

const MSG_SQL = "CREATE TABLE IF NOT EXISTS messages (id INT NOT NULL AUTO_INCREMENT PRIMARY KEY, uid CHAR(32) NOT NULL UNIQUE, at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, kind VARCHAR(10) NOT NULL, status VARCHAR(10) NOT NULL DEFAULT 'new', topic VARCHAR(20) NOT NULL DEFAULT '', source_page VARCHAR(200) NOT NULL DEFAULT '', checked VARCHAR(10) NOT NULL DEFAULT '', score DECIMAL(3,2) NULL, data_enc MEDIUMTEXT NOT NULL, note_enc TEXT NULL, handled_by VARCHAR(100) NOT NULL DEFAULT '', handled_at DATETIME NULL, KEY (status, kind), KEY (at)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
const RATE_SQL = 'CREATE TABLE IF NOT EXISTS form_rate (id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY, at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, ip_hash CHAR(64) NOT NULL, KEY (ip_hash, at), KEY (at)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
const MSG_KINDS = ['contact' => '一般聯絡', 'ad' => '廣告合作', 'shop' => '店家刊登'];
const MSG_STATUS = ['new' => '未讀', 'replied' => '已回覆', 'done' => '已處理', 'rejected' => '未通過', 'spam' => '垃圾']; // 未通過只用在店家刊登
// 主旨（和 app.js 的 TOPICS 相同）：[名稱, 表單種類]
const MSG_TOPICS = ['opinion' => ['意見與建議', 'contact'], 'fix' => ['資料勘誤', 'contact'], 'coop' => ['合作洽談', 'contact'], 'ad' => ['廣告與版位合作', 'ad'], 'shop' => ['店家資料更正或下架', 'contact'], 'privacy' => ['個人資料查詢或刪除', 'contact'], 'other' => ['其他', 'contact']];
// 店家申請的類型（和 app.js 的 JOIN_TYPES 相同）→ 建立店家時預選的網站類型；空白＝由管理者選
const JOIN_TYPES = ['酒舖/專賣店' => '酒舖', '餐廳/居酒屋' => '餐廳・居酒屋', '清酒吧' => '餐廳・居酒屋', '百貨/量販酒區' => '酒舖', '其他' => ''];
const JOIN_SOURCE = '店家申請 #'; // shops.source＝這個字＋訊息編號，用來避免同一份申請建立兩次
// 不公開的店家手機：加密後放在這裡，shops.phone 留空
const PRIVATE_SQL = 'CREATE TABLE IF NOT EXISTS shop_private (shop_id INT NOT NULL PRIMARY KEY, phone_enc VARCHAR(255) NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
const MSG_CHECKED = ['ok' => '通過', 'low' => '分數偏低，自動歸到垃圾', 'trap' => '疑似自動程式，自動歸到垃圾', 'down' => '未驗證（當時連不上 Google）'];
const FORM_PER_HOUR = 8;      // 同一個 IP 每小時
const FORM_ALL_PER_HOUR = 200; // 全站每小時，避免被灌爆
const CAPTCHA_MIN = 0.5;

// 加密金鑰、reCAPTCHA 金鑰都設定好，表單才開放
function form_ready(): bool {
  $c = app_config(); $ok = function ($k) use ($c): bool { return preg_match('/^[A-Za-z0-9_-]{30,80}$/', (string)($c[$k] ?? '')) === 1; };
  return data_key_ready() && $ok('recaptcha_site_key') && $ok('recaptcha_secret');
}
// 去掉控制字元和會改變文字方向的隱形字元；$multi 保留換行
function clean_text($v, bool $multi = false): string {
  if (!is_string($v) || !mb_check_encoding($v, 'UTF-8')) return '';
  $v = str_replace(["\r\n", "\r"], "\n", $v);
  $v = (string)preg_replace($multi ? '/[\x00-\x09\x0b-\x1f\x7f\x{200b}-\x{200f}\x{202a}-\x{202e}\x{2066}-\x{2069}]+/u' : '/[\x00-\x1f\x7f\x{200b}-\x{200f}\x{202a}-\x{202e}\x{2066}-\x{2069}]+/u', ' ', $v);
  return trim($v);
}
function ulen(string $s): int { return mb_strlen($s, 'UTF-8'); }
// 檢查一般聯絡表單。回傳 [錯誤訊息, 種類, 主旨, 要加密的資料]
function read_contact(array $x): array {
  $t = is_string($x['topic'] ?? null) && isset(MSG_TOPICS[$x['topic']]) ? $x['topic'] : '';
  $d = ['name' => clean_text($x['name'] ?? ''), 'email' => clean_text($x['email'] ?? ''), 'line' => clean_text($x['line'] ?? ''), 'body' => clean_text($x['body'] ?? '', true)];
  $e = '';
  if ($t === '') $e = '請選擇主旨。';
  elseif ($d['name'] === '' || ulen($d['name']) > 50) $e = '請填寫稱呼（50 字以內）。';
  elseif ($d['email'] === '' && $d['line'] === '') $e = 'Email 或 LINE ID 請至少填一項，我們才能回覆您。';
  elseif ($d['email'] !== '' && (strlen($d['email']) > 120 || !filter_var($d['email'], FILTER_VALIDATE_EMAIL))) $e = 'Email 格式不正確。';
  elseif (ulen($d['line']) > 50) $e = 'LINE ID 請在 50 字以內。';
  elseif (ulen($d['body']) < 5 || ulen($d['body']) > 2000) $e = '內容請填 5–2000 字。';
  return [$e, $t === '' ? '' : MSG_TOPICS[$t][1], $t, $d];
}
// 檢查店家刊登申請。回傳格式同上。name／email／line／tel 是聯絡人，不公開；其他是店家資料
function read_join(array $x): array {
  $d = ['shop' => clean_text($x['shop'] ?? ''), 'type' => clean_text($x['type'] ?? ''), 'city' => clean_text($x['city'] ?? ''), 'address' => clean_text($x['address'] ?? ''), 'phone' => clean_text($x['phone'] ?? ''), 'url' => clean_text($x['url'] ?? ''), 'intro' => clean_text($x['intro'] ?? ''), 'note' => clean_text($x['note'] ?? ''), 'others' => clean_text($x['others'] ?? ''),
    'name' => clean_text($x['name'] ?? ''), 'tel' => clean_text($x['tel'] ?? ''), 'email' => clean_text($x['email'] ?? ''), 'line' => clean_text($x['line'] ?? '')];
  $ids = is_array($x['brands'] ?? null) ? array_values(array_unique(array_filter($x['brands'], function ($v) { return is_int($v) && $v > 0; }))) : []; $d['brands'] = array_slice($ids, 0, 100);
  $tel = function (string $s): bool { return $s === '' || preg_match('/^[\d+\-() #轉]{6,30}$/u', $s) === 1; };
  $e = '';
  if ($d['shop'] === '' || ulen($d['shop']) > 60) $e = '請填寫店名（60 字以內）。';
  elseif (!isset(JOIN_TYPES[$d['type']])) $e = '請選擇類型。';
  elseif (!in_array($d['city'], TW_CITIES, true)) $e = '請選擇縣市。';
  elseif (ulen($d['address']) > 120) $e = '地址請在 120 字以內。';
  elseif (!$tel($d['phone'])) $e = '店家電話格式不正確。';
  elseif ($d['url'] !== '' && (strlen($d['url']) > 300 || !preg_match('#^https://[^\s<>"]+$#', $d['url']))) $e = '網址請填 https:// 開頭。';
  elseif (ulen($d['intro']) > 100 || ulen($d['note']) > 120 || ulen($d['others']) > 500) $e = '簡介、備註或其他酒款太長了，請縮短一點。';
  elseif (!$d['brands'] && $d['others'] === '') $e = '請至少選一支有賣的酒，或寫在「其他有賣的酒」。';
  elseif ($d['name'] === '' || ulen($d['name']) > 50) $e = '請填寫聯絡人（50 字以內）。';
  elseif ($d['tel'] === '' && $d['email'] === '' && $d['line'] === '') $e = '聯絡電話、Email、LINE ID 請至少填一項，我們才能與您聯繫。';
  elseif (!$tel($d['tel'])) $e = '聯絡電話格式不正確。';
  elseif ($d['email'] !== '' && (strlen($d['email']) > 120 || !filter_var($d['email'], FILTER_VALIDATE_EMAIL))) $e = 'Email 格式不正確。';
  elseif (ulen($d['line']) > 50) $e = 'LINE ID 請在 50 字以內。';
  elseif (($x['owner'] ?? null) !== true || ($x['agree'] ?? null) !== true) $e = '請勾選兩項確認。';
  return [$e, 'shop', 'join', $d];
}
function source_page($v): string { return is_string($v) && preg_match('#^/[A-Za-z0-9/_-]{0,190}$#', $v) ? $v : ''; }

// 網站前面有 Cloudflare：只有連線真的來自 Cloudflare 時，才採用它提供的訪客 IP（否則任何人都能偽造這個標頭）
// 網段來源：https://www.cloudflare.com/ips/
const CF_NETS = ['173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18', '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17', '162.158.0.0/15', '104.16.0.0/13', '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22', '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32', '2405:8100::/32', '2a06:98c0::/29', '2c0f:f248::/32'];
function ip_in(string $ip, string $net): bool {
  [$n, $bits] = explode('/', $net); $a = @inet_pton($ip); $b = inet_pton($n); $bits = (int)$bits;
  if ($a === false || strlen($a) !== strlen($b)) return false;
  $full = intdiv($bits, 8); if (substr($a, 0, $full) !== substr($b, 0, $full)) return false;
  $rest = $bits % 8; if ($rest === 0) return true;
  $m = 0xff << (8 - $rest) & 0xff; return (ord($a[$full]) & $m) === (ord($b[$full]) & $m);
}
function visitor_ip(array $srv): string {
  $ip = (string)($srv['REMOTE_ADDR'] ?? ''); $cf = (string)($srv['HTTP_CF_CONNECTING_IP'] ?? '');
  if ($cf !== '' && filter_var($cf, FILTER_VALIDATE_IP)) foreach (CF_NETS as $n) if (ip_in($ip, $n)) { $ip = $cf; break; }
  // IPv6 的使用者通常分到整個 /64，以網段計算，避免換位址就繞過限制
  $b = @inet_pton($ip); return $b !== false && strlen($b) === 16 ? bin2hex(substr($b, 0, 8)) : $ip;
}
// 只存 IP 的雜湊，不存 IP；超過一天就刪除。回傳 false＝送太多次
function rate_ok(PDO $db, string $ip): bool {
  $keys = data_keys(); $h = hash_hmac('sha256', 'ip:' . $ip, $keys[min(array_keys($keys))]);
  rate_clean($db);
  $db->prepare('INSERT INTO form_rate (ip_hash) VALUES (?)')->execute([$h]); // 先記再數：同時送很多次也不會超過
  $q = $db->prepare('SELECT COUNT(*) FROM form_rate WHERE ip_hash = ? AND at > NOW() - INTERVAL 1 HOUR'); $q->execute([$h]);
  if ((int)$q->fetchColumn() > FORM_PER_HOUR) return false;
  return (int)$db->query('SELECT COUNT(*) FROM form_rate WHERE at > NOW() - INTERVAL 1 HOUR')->fetchColumn() <= FORM_ALL_PER_HOUR;
}
function rate_clean(PDO $db): void { $db->exec(RATE_SQL); $db->exec('DELETE FROM form_rate WHERE at < NOW() - INTERVAL 1 DAY'); }

// reCAPTCHA v3。回傳 [ok／low／bad／down, 分數]。down＝連不上 Google，訊息照收並標示
function captcha_check(string $token, string $action, string $host): array {
  $c = app_config(); $url = 'https://www.google.com/recaptcha/api/siteverify';
  $t = (string)($c['recaptcha_test_url'] ?? ''); if (preg_match('#^http://127\.0\.0\.1:\d+/$#', $t)) $url = $t; // 只給自動測試用，只能是本機
  $body = http_build_query(['secret' => (string)$c['recaptcha_secret'], 'response' => $token]); $r = false;
  if (function_exists('curl_init')) {
    $h = curl_init($url); curl_setopt_array($h, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 6, CURLOPT_CONNECTTIMEOUT => 3]);
    $r = curl_exec($h); if (curl_getinfo($h, CURLINFO_HTTP_CODE) !== 200) $r = false;
  } else $r = @file_get_contents($url, false, stream_context_create(['http' => ['method' => 'POST', 'header' => 'Content-Type: application/x-www-form-urlencoded', 'content' => $body, 'timeout' => 6]]));
  $j = is_string($r) ? json_decode($r, true) : null;
  if (!is_array($j) || !isset($j['success'])) return ['down', null];
  if ($j['success'] !== true) {
    // 金鑰設定錯誤是我們的問題，不能讓訪客的訊息消失
    if (array_intersect((array)($j['error-codes'] ?? []), ['missing-input-secret', 'invalid-input-secret'])) { error_log('sakego form: recaptcha_secret invalid'); return ['down', null]; }
    return ['bad', null];
  }
  $strip = function (string $h): string { return (string)preg_replace('/^www\./', '', strtolower($h)); };
  if (($j['action'] ?? '') !== $action || $strip((string)($j['hostname'] ?? '')) !== $strip($host)) return ['bad', null];
  $s = max(0.0, min(1.0, (float)($j['score'] ?? 0)));
  return [$s >= CAPTCHA_MIN ? 'ok' : 'low', $s];
}
function msg_store(PDO $db, string $kind, string $topic, array $data, string $src, string $checked, ?float $score): int {
  $uid = bin2hex(random_bytes(16));
  $db->prepare('INSERT INTO messages (uid, kind, status, topic, source_page, checked, score, data_enc) VALUES (?,?,?,?,?,?,?,?)')
    ->execute([$uid, $kind, in_array($checked, ['low', 'trap'], true) ? 'spam' : 'new', $topic, $src, $checked, $score, enc(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'msg:' . $uid)]);
  return (int)$db->lastInsertId();
}
function msg_data(array $r): array { try { $d = json_decode(dec($r['data_enc'], 'msg:' . $r['uid']), true); return is_array($d) ? $d : []; } catch (Throwable $e) { return []; } }
function msg_note(array $r): string { if ((string)$r['note_enc'] === '') return ''; try { return dec($r['note_enc'], 'note:' . $r['uid']); } catch (Throwable $e) { return '（打不開）'; } }

// 通知信：只說有新訊息，不放任何內容。10 分鐘內已經有別的新訊息時不重複寄
function notify_email(PDO $db): string { try { $q = $db->query("SELECT v FROM settings WHERE k = 'notify_email'"); return (string)$q->fetchColumn(); } catch (PDOException $e) { return ''; } }
function msg_notify(PDO $db, int $id, string $kind): void {
  $to = notify_email($db); if (!filter_var($to, FILTER_VALIDATE_EMAIL)) return;
  $q = $db->prepare("SELECT COUNT(*) FROM messages WHERE id < ? AND status <> 'spam' AND at > NOW() - INTERVAL 10 MINUTE"); $q->execute([$id]);
  if ((int)$q->fetchColumn() > 0) return;
  $ok = @mail($to, '=?UTF-8?B?' . base64_encode('杉玉錄有新的聯絡訊息') . '?=', "收到新的訊息（" . MSG_KINDS[$kind] . "）。\n\n請到後台查看：\nhttps://www.sakego.com.tw/manage/?p=inbox\n\n為了保護個資，這封信不含訊息內容。\n",
    "From: noreply@sakego.com.tw\r\nMIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit");
  if (!$ok) error_log('sakego form: notify mail failed');
}

// ---- 隱碼 ----
function mask_name(string $s): string { $n = ulen($s); return $n === 0 ? '' : ($n === 1 ? '＊' : mb_substr($s, 0, 1, 'UTF-8') . str_repeat('＊', max(1, min(4, $n - 2))) . ($n > 2 ? mb_substr($s, -1, 1, 'UTF-8') : '')); }
function mask_email(string $s): string { $p = strrpos($s, '@'); return $p === false ? '' : substr($s, 0, $p > 2 ? 2 : 1) . '＊＊＊' . substr($s, $p); }
// 電話只留最後 3 碼（和隱私權說明寫的一致）
function mask_phone(string $s): string { $n = (string)preg_replace('/\D/', '', $s); return $n === '' ? '' : (strlen($n) < 6 ? '＊＊＊' : '＊＊＊＊-＊＊＊-' . substr($n, -3)); }
// 地址只留縣市與行政區
function mask_address(string $a, string $city = ''): string {
  if ($a === '') return ''; $a = str_replace('台', '臺', (string)preg_replace('/^[\d\s-]+/', '', $a));
  if (preg_match('/^(\D{2}[縣市])/u', $a, $m) && in_array($m[1], TW_CITIES, true)) { $city = $m[1]; $a = mb_substr($a, 3, null, 'UTF-8'); }
  return $city . (preg_match('/^\s*(平鎮區|左鎮區|前鎮區|新市區|[^\d\s]{1,3}?[區鄉鎮市])/u', $a, $m) ? $m[1] : '') . '＊＊＊';
}
function mask_id(string $s): string { return $s === '' ? '' : mb_substr($s, 0, ulen($s) > 2 ? 2 : 1, 'UTF-8') . '＊＊＊'; }
// 內文預覽：先遮掉本人填的姓名與聯絡方式、任何 Email 和 6 位以上的號碼，再取前 20 字
function mask_text(string $s, array $own, int $n = 20): string {
  foreach ($own as $o) if (ulen((string)$o) > 1) $s = str_ireplace((string)$o, '＊＊＊', $s);
  $s = (string)preg_replace(['/[^\s@，。、：]+@[^\s@，。、]+/u', '/[+(（]?\d(?:[\s().（）-]*\d){5,}/u', '/\s+/u'], ['＊＊＊', '＊＊＊', ' '], $s);
  return mb_substr($s, 0, $n, 'UTF-8') . (ulen($s) > $n ? '…' : '');
}

// ---- 店家不公開的手機 ----
function phone_key(string $s): string { $n = (string)preg_replace('/\D/', '', mb_convert_kana($s, 'as', 'UTF-8')); return strpos($n, '886') === 0 ? '0' . ltrim(substr($n, 3), '0') : $n; }
function is_mobile(string $s): bool { return preg_match('/^09\d{8}/', phone_key($s)) === 1; }
function private_phone(PDO $db, int $id): string { $q = $db->prepare('SELECT phone_enc FROM shop_private WHERE shop_id = ?'); $q->execute([$id]); $v = $q->fetchColumn(); return is_string($v) ? dec($v, 'shop-phone:' . $id) : ''; }
function private_phone_set(PDO $db, int $id, string $phone): void {
  if ($phone === '') { $db->prepare('DELETE FROM shop_private WHERE shop_id = ?')->execute([$id]); return; }
  $e = enc($phone, 'shop-phone:' . $id); if (dec($e, 'shop-phone:' . $id) !== $phone) throw new RuntimeException('encrypt_check');
  $db->prepare('INSERT INTO shop_private (shop_id, phone_enc) VALUES (?, ?) ON DUPLICATE KEY UPDATE phone_enc = VALUES(phone_enc)')->execute([$id, $e]);
}
// 存店家電話：公開的放 shops.phone；不公開的加密，shops.phone 留空。沒有加密金鑰時維持原本做法（公開頁面一樣不會顯示）
function shop_phone_save(PDO $db, int $id, string $phone, bool $public): void {
  $hide = !$public && $phone !== '' && data_key_ready();
  $db->prepare('UPDATE shops SET phone = ?, phone_public = ? WHERE id = ?')->execute([$hide ? '' : $phone, $public ? 1 : 0, $id]);
  private_phone_set($db, $id, $hide ? $phone : '');
}
