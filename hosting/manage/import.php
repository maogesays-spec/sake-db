<?php
// 給網站自動更新用（POST JSON，Header 帶 X-Sync-Key）：寫入最新的 Sakenowa 資料
declare(strict_types=1);
require dirname(__DIR__) . '/inc/db.php';
require dirname(__DIR__) . '/inc/sync.php';
sync_auth('POST');
$raw = (string)file_get_contents('php://input', false, null, 0, 20000001);
$x = strlen($raw) <= 20000000 ? json_decode($raw, true) : null;
if (!is_array($x)) { http_response_code(400); echo '{"error":"json"}'; exit; }
try { echo json_encode(['result' => core_import(app_db(), $x, 'system')]); }
catch (DomainException $e) { http_response_code(422); echo json_encode(['error' => $e->getMessage()], JSON_UNESCAPED_UNICODE); }
catch (Throwable $e) { http_response_code(503); echo '{"error":"database"}'; }
