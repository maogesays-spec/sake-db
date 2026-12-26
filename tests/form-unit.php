<?php
// 隱碼、輸入清理、訪客 IP 的單元測試：php tests/form-unit.php
declare(strict_types=1);
require dirname(__DIR__) . '/hosting/inc/inbox.php';
$bad = 0; function t(string $n, $got, $want): void { global $bad; $ok = $got === $want; echo ($ok ? 'ok   ' : 'FAIL ') . $n . ($ok ? '' : ' ' . json_encode($got, JSON_UNESCAPED_UNICODE)) . "\n"; if (!$ok) $bad++; }
t('姓名 3 字', mask_name('王小明'), '王＊明'); t('姓名 2 字', mask_name('王明'), '王＊'); t('姓名 1 字', mask_name('王'), '＊'); t('姓名空白', mask_name(''), '');
t('Email', mask_email('isabella@example.com'), 'is＊＊＊@example.com'); t('短 Email', mask_email('ab@example.com'), 'a＊＊＊@example.com'); t('LINE', mask_id('sakelover'), 'sa＊＊＊'); t('短 LINE', mask_id('ab'), 'a＊＊＊');
t('預覽遮掉號碼與 Email', mask_text('打 0912-345-678 或 (02) 2345-6789，寄 a@b.co 給王小明', ['王小明'], 200), '打 ＊＊＊ 或 ＊＊＊，寄 ＊＊＊ 給＊＊＊');
t('預覽保留短數字', mask_text('排名第 95 名、2026 年', [], 200), '排名第 95 名、2026 年'); t('預覽 20 字', mask_text(str_repeat('酒', 30), []), str_repeat('酒', 20) . '…');
t('清掉隱形字元', clean_text("a\u{202e}b\nc"), 'a b c'); t('內文保留換行', clean_text("a\r\nb\0c", true), "a\nb c"); t('不是 UTF-8', clean_text("\xff"), ''); t('不是文字', clean_text(['a']), '');
t('手機只留末 3 碼', mask_phone('0912-345-678'), '＊＊＊＊-＊＊＊-678'); t('短號碼全遮', mask_phone('110'), '＊＊＊'); t('空電話', mask_phone(''), '');
t('地址留縣市與行政區', mask_address('台北市大安區測試路1號', '臺北市'), '臺北市大安區＊＊＊'); t('地址沒寫縣市', mask_address('平鎮區測試路1號', '桃園市'), '桃園市平鎮區＊＊＊'); t('郵遞區號', mask_address('106 臺北市大安區測試路1號', ''), '臺北市大安區＊＊＊'); t('看不出行政區就全遮', mask_address('測試路1號', '臺中市'), '臺中市＊＊＊');
t('手機判斷', [is_mobile('0912-345-678'), is_mobile('+886 912 345 678'), is_mobile('02-2345-6789')], [true, true, false]);
t('來源頁', source_page('/brand/109/'), '/brand/109/'); t('來源頁擋外部網址', source_page('//evil.example/'), ''); t('來源頁擋特殊字元', source_page('/a?b=<'), '');
$ip = function (string $r, string $cf = ''): string { return visitor_ip(['REMOTE_ADDR' => $r] + ($cf !== '' ? ['HTTP_CF_CONNECTING_IP' => $cf] : [])); };
t('直接連線', $ip('203.0.113.5'), '203.0.113.5'); t('直接連線不能偽造', $ip('203.0.113.5', '198.51.100.1'), '203.0.113.5'); t('經過 Cloudflare', $ip('172.70.1.1', '198.51.100.1'), '198.51.100.1'); t('Cloudflare 網段邊界內', $ip('172.71.255.255', '198.51.100.1'), '198.51.100.1'); t('Cloudflare 網段邊界外', $ip('172.72.0.0', '198.51.100.1'), '172.72.0.0');
t('Cloudflare IPv6', $ip('2606:4700::1', '198.51.100.1'), '198.51.100.1'); t('IPv6 以 /64 計算', $ip('2001:db8:1:2::1') === $ip('2001:db8:1:2:ffff::9'), true); t('不同 /64 分開計算', $ip('2001:db8:1:2::1') === $ip('2001:db8:1:3::1'), false); t('標頭不是 IP', $ip('172.70.1.1', 'abc'), '172.70.1.1');
exit($bad ? 1 : 0);
