<?php
// 主機排程（cPanel → Cron 工作）每天執行一次。只能從主機執行，不能從網址打開。成功時不輸出，失敗才輸出，主機會寄信通知
declare(strict_types=1);
if (isset($_SERVER['REQUEST_METHOD']) || isset($_SERVER['HTTP_HOST'])) { http_response_code(404); exit; }
@ini_set('memory_limit', '256M'); @set_time_limit(300);
require __DIR__ . '/backup.php';
try { bk_make(app_db()); }
catch (Throwable $e) {
  $m = ['no_public_key' => '還沒在後台設定備份公鑰', 'busy' => '另一個備份正在進行', 'write_failed' => '備份檔寫入失敗，可能是主機空間不足'][$e->getMessage()] ?? '產生備份失敗（' . get_class($e) . '）';
  echo '杉玉錄每日備份：' . $m . "\n"; exit(1);
}