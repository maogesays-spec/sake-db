<?php
// 給網站自動建置用（GET，Header 帶 X-Sync-Key）：?rev=1 只回版本碼，否則回完整網站資料
declare(strict_types=1);
require dirname(__DIR__) . '/inc/db.php';
require dirname(__DIR__) . '/inc/sync.php';
sync_auth('GET');
try { $j = export_json(app_db()); $rev = json_rev($j); header('X-Data-Rev: ' . $rev); echo isset($_GET['rev']) ? json_encode(['rev' => $rev]) : $j; }
catch (Throwable $e) { http_response_code(503); echo '{"error":"database"}'; }
