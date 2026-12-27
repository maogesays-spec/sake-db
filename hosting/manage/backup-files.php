<?php
// 讓使用者的電腦自動取回加密備份（GET，Header 帶 X-Backup-Key）：沒有 f 時回清單，有 f 時回檔案。金鑰只能下載加密過的備份，不能做別的事
declare(strict_types=1);
require dirname(__DIR__) . '/inc/backup.php';
ini_set('display_errors', '0'); header('Cache-Control: no-store'); header('X-Robots-Tag: noindex'); header('X-Content-Type-Options: nosniff');
$want = (string)(bk_state()['dl'] ?? ''); $got = (string)($_SERVER['HTTP_X_BACKUP_KEY'] ?? '');
if (strlen($want) !== 64) { http_response_code(404); exit; }
if (!hash_equals($want, hash('sha256', $got))) { usleep(300000); http_response_code(401); exit; }
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') { header('Allow: GET'); http_response_code(405); exit; }
$ask = $_GET['f'] ?? null;
if ($ask === null) {
  @touch(bk_dir() . '/pulled');
  header('Content-Type: application/json'); echo json_encode(['files' => array_map(function ($f) { return ['name' => $f['name'], 'size' => $f['size'], 'sha256' => hash_file('sha256', bk_dir() . '/' . $f['name'])]; }, bk_files())], JSON_THROW_ON_ERROR); exit;
}
foreach (bk_files() as $f) if ($f['name'] === $ask) { // 只給清單裡有的檔案
  header('Content-Type: application/octet-stream'); header('Content-Length: ' . $f['size']); readfile(bk_dir() . '/' . $f['name']); exit;
}
http_response_code(404);