<?php
// 酒友提供酒標照片（網站「掃條碼查酒」頁，辨識完、使用者勾選同意後才送）
// POST multipart：token（辨識結果的憑證）、photo（剛剛辨識的那張）、agree=1、src（shot 現拍／upload 上傳）
// 只接受本站頁面送出；照片先進後台待審，不會自動刊登
declare(strict_types=1);
ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex, nofollow');
header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'");
require dirname(__DIR__) . '/inc/inbox.php'; // visitor_ip()
require dirname(__DIR__) . '/inc/photo.php';
function out(int $code, array $x): void { http_response_code($code); echo json_encode($x, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); exit; }
$SORRY = '照片沒有送出，請稍後再試。';
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') { header('Allow: POST'); out(405, ['error' => '不支援這個方式。']); }
$host = strtolower((string)($_SERVER['HTTP_HOST'] ?? '')); $o = parse_url((string)($_SERVER['HTTP_ORIGIN'] ?? ''));
if (!is_array($o) || $host === '' || strtolower(($o['host'] ?? '') . (isset($o['port']) ? ':' . $o['port'] : '')) !== $host) out(403, ['error' => $SORRY]);
if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > LABEL_MAX_BYTES + 100000) out(413, ['error' => '照片太大了。']);
if (($_POST['agree'] ?? '') !== '1') out(422, ['error' => '請先勾選同意提供。']);
$u = $_FILES['photo'] ?? null;
if (!is_array($u) || ($u['error'] ?? 1) !== UPLOAD_ERR_OK || !is_uploaded_file((string)$u['tmp_name']) || (int)$u['size'] > LABEL_MAX_BYTES) out(422, ['error' => '照片沒有送出，請重新辨識一次。']);
try { $db = app_db(); $e = photo_submit($db, label_who('photo', visitor_ip($_SERVER)), is_string($_POST['token'] ?? null) ? $_POST['token'] : '', (string)file_get_contents((string)$u['tmp_name']), is_string($_POST['src'] ?? null) ? $_POST['src'] : ''); }
catch (Throwable $e) { out(503, ['error' => $SORRY]); }
if ($e !== '') out(422, ['error' => $e]);
out(200, ['ok' => true]);
