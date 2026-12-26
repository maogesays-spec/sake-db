<?php
// 共用：讀設定檔、連資料庫。設定檔放在網站資料夾的「上一層」，不在公開目錄、也不進程式包。
declare(strict_types=1);

function app_config(): array {
  static $c = null;
  if ($c === null) {
    $f = dirname(__DIR__, 2) . '/sakego-config.php';
    // 設定檔打錯符號時不能讓整個網站停擺：標記錯誤，API 與 LINE 改用最後一次正常的店家清單
    try { $c = is_file($f) ? (require $f) : []; } catch (Throwable $e) { $c = ['_error' => '第 ' . $e->getLine() . ' 行附近']; }
    if (!is_array($c)) $c = ['_error' => '內容不完整'];
  }
  return $c;
}
// 連線失敗會丟出 PDOException；呼叫端不可把錯誤訊息直接顯示給訪客
function app_db(?array $c = null): PDO {
  $c = $c ?? app_config();
  if (empty($c['db_name']) || empty($c['db_user'])) throw new RuntimeException('config_missing');
  $dsn = 'mysql:host=' . ($c['db_host'] ?? 'localhost') . (isset($c['db_port']) ? ';port=' . (int)$c['db_port'] : '') . ';dbname=' . $c['db_name'] . ';charset=utf8mb4';
  return new PDO($dsn, (string)$c['db_user'], (string)($c['db_pass'] ?? ''), [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false, PDO::ATTR_TIMEOUT => 3,
  ]);
}
