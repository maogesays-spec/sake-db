<?php
// 個資加密與後台驗證碼（TOTP）。金鑰只放在設定檔的 data_key，不進程式碼、不進資料庫。
declare(strict_types=1);
require_once __DIR__ . '/db.php';

// ---- 加密：AES-256-GCM。格式 v版本:base64(iv 12 + tag 16 + 密文)，換金鑰時加 data_key_2，舊資料照樣讀得到 ----
function data_keys(): array {
  $c = app_config(); $o = [];
  for ($i = 1; $i <= 9; $i++) { $k = $c[$i === 1 ? 'data_key' : 'data_key_' . $i] ?? ''; if (is_string($k) && preg_match('/^[0-9a-f]{64}$/i', $k)) $o[$i] = (string)hex2bin($k); }
  return $o;
}
function crypto_ok(): bool { return function_exists('openssl_encrypt') && in_array('aes-256-gcm', openssl_get_cipher_methods(), true); }
function data_key_ready(): bool { return crypto_ok() && data_keys() !== []; }
// $ctx：這筆資料放在哪裡，例如 otp:帳號。搬到別的欄位就解不開，避免被調包
function enc(string $plain, string $ctx): string {
  $keys = data_keys(); if (!crypto_ok() || !$keys) throw new RuntimeException('no_data_key');
  $v = max(array_keys($keys)); $iv = random_bytes(12); $tag = '';
  $c = openssl_encrypt($plain, 'aes-256-gcm', $keys[$v], OPENSSL_RAW_DATA, $iv, $tag, $ctx, 16);
  if ($c === false) throw new RuntimeException('encrypt_failed');
  return 'v' . $v . ':' . base64_encode($iv . $tag . $c);
}
function dec(string $s, string $ctx): string {
  if (!preg_match('/^v([1-9]):([A-Za-z0-9+\/=]+)$/', $s, $m)) throw new RuntimeException('bad_format');
  $k = data_keys()[(int)$m[1]] ?? null; $b = base64_decode($m[2], true);
  if ($k === null || $b === false || strlen($b) < 28) throw new RuntimeException('no_data_key');
  $p = openssl_decrypt(substr($b, 28), 'aes-256-gcm', $k, OPENSSL_RAW_DATA, substr($b, 0, 12), substr($b, 12, 16), $ctx);
  if ($p === false) throw new RuntimeException('decrypt_failed');
  return $p;
}

// ---- 驗證碼（RFC 6238：30 秒、6 位數、SHA-1，和 Google／Microsoft Authenticator 相同）----
const OTP_TABLES = [
  'CREATE TABLE IF NOT EXISTS admin_otp (username VARCHAR(100) NOT NULL PRIMARY KEY, secret_enc VARCHAR(255) NOT NULL, last_step BIGINT NOT NULL DEFAULT 0, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
  'CREATE TABLE IF NOT EXISTS admin_recovery (id INT NOT NULL AUTO_INCREMENT PRIMARY KEY, username VARCHAR(100) NOT NULL, code_hash VARCHAR(255) NOT NULL, used_at DATETIME NULL, KEY (username)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
];
const OTP_MAX_FAIL = 5;
function base32(string $b): string {
  $a = implode('', range('A', 'Z')) . '234567'; $bits = ''; $o = '';
  foreach (str_split($b) as $c) $bits .= str_pad(decbin(ord($c)), 8, '0', STR_PAD_LEFT);
  foreach (str_split($bits, 5) as $x) $o .= $a[(int)bindec(str_pad($x, 5, '0'))];
  return $o;
}
function totp_at(string $secret, int $step): string {
  $h = hash_hmac('sha1', pack('J', $step), $secret, true); $p = ord($h[19]) & 15;
  return str_pad((string)((unpack('N', substr($h, $p, 4))[1] & 0x7fffffff) % 1000000), 6, '0', STR_PAD_LEFT);
}
// 相符時回傳時間格編號，不符回 0。容許前後各 30 秒的時鐘誤差
function totp_step(string $secret, string $code, int $now): int {
  $s = intdiv($now, 30); $hit = 0;
  foreach ([-1, 0, 1] as $d) if (hash_equals(totp_at($secret, $s + $d), $code)) $hit = $s + $d;
  return $hit;
}
function otp_row(PDO $db, string $u): ?array { $q = $db->prepare('SELECT * FROM admin_otp WHERE username = ?'); $q->execute([$u]); return $q->fetch() ?: null; }
function sec_audit(PDO $db, string $u, string $action): void { $db->prepare('INSERT INTO audit_log (username, action, target) VALUES (?,?,?)')->execute([$u, $action, 'admin:' . $u]); }

// 檢查驗證碼或備援碼。回傳 [通過, 錯誤訊息, 是否用了備援碼]。連錯 5 次鎖 15 分鐘；用過的碼不能再用
function otp_check(PDO $db, string $u, string $code): array {
  $k = 'otp:' . $u;
  $n = function () use ($db, $k): int { $q = $db->prepare('SELECT COUNT(*) FROM login_attempts WHERE username = ? AND at > NOW() - INTERVAL 15 MINUTE'); $q->execute([$k]); return (int)$q->fetchColumn(); };
  $locked = '輸入錯誤太多次，請 15 分鐘後再試。';
  if ($n() >= OTP_MAX_FAIL) return [false, $locked, false];
  $db->prepare('INSERT INTO login_attempts (username) VALUES (?)')->execute([$k]); // 先記一次，通過後再清掉：同時送很多次也猜不了更多
  if ($n() > OTP_MAX_FAIL) return [false, $locked, false];
  $code = strtoupper((string)preg_replace('/[\s-]+/', '', $code)); $ok = false; $rec = false;
  if (preg_match('/^\d{6}$/', $code)) {
    $row = otp_row($db, $u); $step = $row ? totp_step(dec($row['secret_enc'], 'otp:' . $u), $code, time()) : 0;
    if ($step > 0) { $q = $db->prepare('UPDATE admin_otp SET last_step = ? WHERE username = ? AND last_step < ?'); $q->execute([$step, $u, $step]); $ok = $q->rowCount() === 1; }
  } elseif (preg_match('/^[A-Z2-9]{10}$/', $code)) {
    $q = $db->prepare('SELECT id, code_hash FROM admin_recovery WHERE username = ? AND used_at IS NULL'); $q->execute([$u]);
    foreach ($q->fetchAll() as $r) if (password_verify($code, $r['code_hash'])) {
      $w = $db->prepare('UPDATE admin_recovery SET used_at = NOW() WHERE id = ? AND used_at IS NULL'); $w->execute([$r['id']]); $ok = $rec = $w->rowCount() === 1; break;
    }
  }
  if ($ok) { $db->prepare('DELETE FROM login_attempts WHERE username = ?')->execute([$k]); sec_audit($db, $u, $rec ? '使用備援碼' : '驗證碼正確'); return [true, '', $rec]; }
  sec_audit($db, $u, '驗證碼錯誤'); usleep(500000);
  if ($n() >= OTP_MAX_FAIL) { sec_audit($db, $u, '驗證碼鎖定 15 分鐘'); return [false, $locked, false]; }
  return [false, '驗證碼不正確，或已經用過。請等 App 換下一組數字再試。', false];
}
function recovery_left(PDO $db, string $u): int { $q = $db->prepare('SELECT COUNT(*) FROM admin_recovery WHERE username = ? AND used_at IS NULL'); $q->execute([$u]); return (int)$q->fetchColumn(); }
// 換一批備援碼：只回傳這一次，資料庫只存雜湊
function recovery_new(PDO $db, string $u): array {
  $a = str_replace(['I', 'O'], '', implode('', range('A', 'Z'))) . '23456789'; $o = []; // 不用容易看錯的 I、O、0、1
  $db->prepare('DELETE FROM admin_recovery WHERE username = ?')->execute([$u]);
  for ($i = 0; $i < 10; $i++) {
    $c = ''; for ($j = 0; $j < 10; $j++) $c .= $a[random_int(0, 31)];
    if (ctype_digit($c)) { $i--; continue; }
    $db->prepare('INSERT INTO admin_recovery (username, code_hash) VALUES (?, ?)')->execute([$u, password_hash($c, PASSWORD_BCRYPT)]);
    $o[] = substr($c, 0, 5) . '-' . substr($c, 5);
  }
  return $o;
}
