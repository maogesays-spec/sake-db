<?php
// Google 廣告的安全設定試驗頁：不收錄、沒有任何連結指到這裡，只給開發測試用；試驗結束後刪除。
// 每次打開都換一組 nonce；預設只回報、不阻擋，網址加 ?enforce=1 才真的阻擋。廣告一律用測試模式
declare(strict_types=1);
ini_set('display_errors', '0');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');
$site = json_decode((string)@file_get_contents(dirname(__DIR__) . '/data/site.json'), true);
$pub = is_array($site) && is_string($site['adsenseId'] ?? null) ? $site['adsenseId'] : '';
if (!preg_match('/^pub-[0-9]{16}$/D', $pub)) { http_response_code(404); header('Content-Type: text/plain; charset=utf-8'); exit('Not found'); }
$slot = is_string($_GET['slot'] ?? null) && preg_match('/^[0-9]{6,12}$/D', $_GET['slot']) ? $_GET['slot'] : '';
$on = ($_GET['enforce'] ?? '') === '1'; $n = base64_encode(random_bytes(18));
header('Content-Type: text/html; charset=utf-8');
// Google 文件建議的設定（strict CSP）
header('Content-Security-Policy' . ($on ? '' : '-Report-Only') . ": object-src 'none'; script-src 'nonce-{$n}' 'unsafe-inline' 'unsafe-eval' 'strict-dynamic' https: http:; base-uri 'none'");
?><!doctype html>
<html lang="zh-Hant"><meta charset="utf-8"><meta name="viewport" content="width=device-width"><title>廣告安全設定試驗</title>
<h1>廣告安全設定試驗</h1><p>模式：<?= $on ? '阻擋' : '只回報' ?></p><pre id="log"></pre>
<script nonce="<?= $n ?>">
const log = m => { document.getElementById('log').textContent += m + '\n'; };
document.addEventListener('securitypolicyviolation', e => log('違反 ' + e.effectiveDirective + ' ' + e.blockedURI + ' ' + e.disposition));
</script>
<script nonce="<?= $n ?>" async src="https://pagead2.googlesyndication.com/pagead/js/adsbygoogle.js?client=ca-<?= $pub ?>" crossorigin="anonymous" id="lib"></script>
<?php if ($slot !== ''): ?>
<ins class="adsbygoogle" style="display:block;min-height:90px" data-ad-client="ca-<?= $pub ?>" data-ad-slot="<?= htmlentities($slot) ?>" data-ad-format="auto" data-adtest="on"></ins>
<?php endif ?>
<script nonce="<?= $n ?>">
const lib = document.getElementById('lib'), ad = document.querySelector('ins');
lib.addEventListener('load', () => log('Google 程式已載入')); lib.addEventListener('error', () => log('Google 程式載入失敗'));
if (ad) { new MutationObserver(() => log('廣告狀態 ' + ad.dataset.adStatus)).observe(ad, { attributeFilter: ['data-ad-status'] }); (window.adsbygoogle = window.adsbygoogle || []).push({}); }
setTimeout(() => log('10 秒到，adsbygoogle.loaded=' + (window.adsbygoogle && window.adsbygoogle.loaded)), 10000);
</script>
</html>
