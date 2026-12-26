<?php
// 加密與驗證碼的單元測試（由 admin.mjs 執行，設定檔已有 data_key）
declare(strict_types=1);
require dirname(__DIR__) . '/hosting/inc/secure.php';
$bad = 0; $t = function (string $n, bool $ok) use (&$bad): void { echo ($ok ? 'ok   ' : 'FAIL ') . $n . "\n"; if (!$ok) $bad++; };
$throws = function (callable $f): bool { try { $f(); return false; } catch (Throwable $e) { return true; } };

// RFC 6238 附錄 B 的標準答案（取後 6 位）
$s = str_repeat('1234567890', 2);
foreach ([59 => '287082', 1111111109 => '081804', 1111111111 => '050471', 1234567890 => '005924', 2000000000 => '279037', 20000000000 => '353130'] as $at => $want) $t("RFC 6238 {$at}", totp_at($s, intdiv($at, 30)) === $want);
$t('前後 30 秒可以', totp_step($s, totp_at($s, 1001), 1000 * 30) === 1001 && totp_step($s, totp_at($s, 999), 1000 * 30) === 999);
$t('超過 30 秒不行', totp_step($s, totp_at($s, 1002), 1000 * 30) === 0 && totp_step($s, '', 1000 * 30) === 0);
$t('base32', base32('foobar') === 'MZXW6YTBOI');

$x = enc('測試 0912-345-678', 'a:1');
$t('加密後看不到原文', strpos($x, '0912') === false && strpos((string)base64_decode(substr($x, 3)), '0912') === false);
$t('解得回來', dec($x, 'a:1') === '測試 0912-345-678');
$t('每次加密結果不同', enc('a', 'a:1') !== enc('a', 'a:1'));
$t('換位置解不開', $throws(function () use ($x) { dec($x, 'a:2'); }));
$b = base64_decode(substr($x, 3)); $b[30] = chr(ord($b[30]) ^ 1);
$t('被改過就解不開', $throws(function () use ($b) { dec('v1:' . base64_encode($b), 'a:1'); }));
$t('不是密文會報錯', $throws(function () { dec('hello', 'a:1'); }));
exit($bad ? 1 : 0);
