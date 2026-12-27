<?php
// 主機排程（cPanel → Cron 工作）每 10 分鐘執行一次。只能從主機執行。平常不輸出；第一次出錯才輸出，避免每 10 分鐘寄一封信
declare(strict_types=1);
if (isset($_SERVER['REQUEST_METHOD']) || isset($_SERVER['HTTP_HOST'])) { http_response_code(404); exit; }
@ini_set('memory_limit', '256M'); @set_time_limit(120);
require __DIR__ . '/notify.php';
$old = (string)(nt_state()['err'] ?? '');
try { $r = notify_site(app_db()); if (in_array($r, ['off', 'same', 'wait', 'sent'], true)) exit(0); }
catch (Throwable $e) { $r = '檢查失敗（' . get_class($e) . '）'; try { nt_state_set(['err' => $r]); } catch (Throwable $x) { /* 下次再試 */ } }
if ($r !== $old) echo '杉玉錄網站自動更新：' . $r . "\n";
exit(1);
