<?php
// 每日加密備份：主機只有公鑰，私鑰由使用者保存，所以主機上的備份檔連主機自己也打不開。
// 檔案格式：第 1 行 SAKEGO-BACKUP-1；第 2 行 JSON（at、kid、key、iv）；其餘是 AES-256-GCM 密文＋16 位元組驗證碼。
// key 是每次隨機產生的檔案金鑰，用 RSA-OAEP（SHA-1）包起來；前兩行也受驗證碼保護。解開後是 gzip 壓縮的 SQL。
declare(strict_types=1);
require_once __DIR__ . '/export.php';

const BK_DAYS = 7;
const BK_MAGIC = "SAKEGO-BACKUP-1\n";
const BK_NAME = '/^sakego-(\d{8})-\d{6}\.skbak$/D';

// 和設定檔一樣放在網站資料夾的上一層，不在公開目錄
function bk_dir(): string { return dirname(__DIR__, 2) . '/sakego-backups'; }
function bk_write(string $name, string $data): void {
  $f = bk_dir() . '/' . $name; $t = $f . '.' . bin2hex(random_bytes(4)) . '.tmp';
  if (@file_put_contents($t, $data) !== strlen($data) || !@chmod($t, 0600) || hash_file('sha256', $t) !== hash('sha256', $data) || !@rename($t, $f)) { @unlink($t); throw new RuntimeException('write_failed'); }
}
function bk_state(): array { $s = json_decode((string)@file_get_contents(bk_dir() . '/state.json'), true); return is_array($s) ? $s : []; }
function bk_state_set(array $x): void {
  if (!is_dir(bk_dir()) && !@mkdir(bk_dir(), 0700)) throw new RuntimeException('mkdir_failed');
  if (!is_file(bk_dir() . '/.htaccess')) bk_write('.htaccess', "Require all denied\n");
  bk_write('state.json', json_encode($x + bk_state(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
}
// 新的在前：[['name', 'size', 'at'], ...]
function bk_files(): array {
  $o = [];
  foreach (@scandir(bk_dir()) ?: [] as $n) if (preg_match(BK_NAME, $n)) $o[] = ['name' => $n, 'size' => (int)filesize(bk_dir() . '/' . $n), 'at' => (int)filemtime(bk_dir() . '/' . $n)];
  usort($o, function ($a, $b) { return strcmp($b['name'], $a['name']); });
  return $o;
}
// 已設定公鑰，但超過 48 小時沒有新備份
function bk_late(): bool { $s = bk_state(); if (empty($s['pub'])) return false; $f = bk_files(); return max($f[0]['at'] ?? 0, (int)($s['pub_at'] ?? 0)) < time() - 172800; }

// 只收 RSA 3072 以上的公鑰；回傳 [標準格式的公鑰, 代號]，不合格回 null
function bk_pub(string $pem): ?array {
  if (strlen($pem) > 2000 || !preg_match('/^-----BEGIN PUBLIC KEY-----[A-Za-z0-9+\/=\s]+-----END PUBLIC KEY-----\s*$/D', $pem)) return null;
  $k = @openssl_pkey_get_public($pem); $d = $k ? openssl_pkey_get_details($k) : false;
  if (!$d || $d['type'] !== OPENSSL_KEYTYPE_RSA || $d['bits'] < 3072) return null;
  return [$d['key'], substr(hash('sha256', (string)base64_decode((string)preg_replace('/-----[^-]+-----|\s/', '', $d['key']))), 0, 16)];
}
function bk_encrypt(string $plain, string $pub, int $now): string {
  $p = bk_pub($pub); if (!$p || !crypto_ok()) throw new RuntimeException('no_public_key');
  $key = random_bytes(32); $iv = random_bytes(12); $w = $tag = '';
  if (!openssl_public_encrypt($key, $w, $p[0], OPENSSL_PKCS1_OAEP_PADDING)) throw new RuntimeException('encrypt_failed');
  $head = BK_MAGIC . json_encode(['at' => gmdate('c', $now), 'kid' => $p[1], 'key' => base64_encode($w), 'iv' => base64_encode($iv)], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
  $c = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, $head, 16);
  if ($c === false) throw new RuntimeException('encrypt_failed');
  return $head . $c . $tag;
}
// 產生一份備份；成功之後才刪掉超過 7 天的舊檔。失敗時留下原因，舊檔不動
function bk_make(PDO $db, ?int $now = null): array {
  $now = $now ?? time(); $s = bk_state(); if (empty($s['pub'])) throw new RuntimeException('no_public_key');
  $lock = @fopen(bk_dir() . '/lock', 'c'); if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) throw new RuntimeException('busy');
  try {
    $z = gzencode(backup_sql($db), 6); if ($z === false) throw new RuntimeException('gzip_failed');
    $n = 'sakego-' . gmdate('Ymd-His', $now + 28800) . '.skbak'; $x = bk_encrypt($z, (string)$s['pub'], $now); bk_write($n, $x);
    $old = gmdate('Ymd', $now + 28800 - (BK_DAYS - 1) * 86400);
    foreach (bk_files() as $f) if (preg_match(BK_NAME, $f['name'], $m) && $m[1] < $old) @unlink(bk_dir() . '/' . $f['name']);
    bk_state_set(['error' => '']);
    return [$n, strlen($x)];
  } catch (Throwable $e) {
    try { bk_state_set(['error' => gmdate('Y-m-d H:i', time() + 28800)]); } catch (Throwable $x) { /* 連狀態都寫不進去時，後台會因為沒有新備份而提醒 */ }
    throw $e;
  } finally { flock($lock, LOCK_UN); fclose($lock); }
}