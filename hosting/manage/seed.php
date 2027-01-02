<?php
// 一次性寫入（POST，Header 帶 X-Sync-Key；部署上傳完成後由 scripts/db-seed.mjs 呼叫）：套用 inc/seeds.php 裡還沒套用過的項目
// 規則：每個 id 只套用一次；人工介紹只寫入空白的欄位；寫入都留操作紀錄（操作者「部署代寫」）
declare(strict_types=1);
require dirname(__DIR__) . '/inc/db.php';
require dirname(__DIR__) . '/inc/sync.php';
require dirname(__DIR__) . '/inc/label.php';
sync_auth('POST');
const SEED_WHO = '部署代寫';

function seed_audit(PDO $db, string $action, string $target, $before, $after): void {
  $j = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
  $db->prepare('INSERT INTO audit_log (username, action, target, before_json, after_json) VALUES (?,?,?,?,?)')->execute([SEED_WHO, mb_substr($action, 0, 50, 'UTF-8'), mb_substr($target, 0, 100, 'UTF-8'), $before === null ? null : json_encode($before, $j), $after === null ? null : json_encode($after, $j)]);
}
function seed_apply(PDO $db, array $s, array $old, bool $ready): array {
  $r = ['id' => $s['id'], 'brand_extras' => [], 'label_share' => null, 'sakes' => []];
  foreach ($s['brand_extras'] ?? [] as $bid => $text) {
    $bid = (int)$bid; $text = trim((string)$text);
    $q = $db->prepare('SELECT 1 FROM brands WHERE id = ? AND seq IS NOT NULL'); $q->execute([$bid]);
    if (!$q->fetchColumn()) { $r['brand_extras'][$bid] = '銘柄不存在，沒有寫入'; continue; }
    $q = $db->prepare('SELECT description FROM brand_extras WHERE brand_id = ? FOR UPDATE'); $q->execute([$bid]); $cur = $q->fetchColumn();
    if ($cur !== false && trim((string)$cur) !== '') { $r['brand_extras'][$bid] = '已經有人工介紹，沒有覆蓋'; continue; }
    if ($cur === false) $db->prepare("INSERT INTO brand_extras (brand_id, seq, description) VALUES (?, (SELECT s FROM (SELECT COALESCE(MAX(seq), -1) + 1 s FROM brand_extras) t), ?)")->execute([$bid, $text]);
    else $db->prepare('UPDATE brand_extras SET description = ? WHERE brand_id = ?')->execute([$text, $bid]);
    seed_audit($db, '銘柄補充：人工介紹（代寫）', 'brand_extras:' . $bid, null, ['description' => $text]);
    $r['brand_extras'][$bid] = '已寫入';
    // 順便回報這個銘柄的酒款數（已上線／全部），方便核對
    $q = $db->prepare("SELECT SUM(status = 'live'), COUNT(*) FROM sakes WHERE brand_id = ?"); $q->execute([$bid]); [$live, $all] = $q->fetch(PDO::FETCH_NUM);
    $r['sakes'][$bid] = ['live' => (int)$live, 'all' => (int)$all];
  }
  if (!empty($s['label_share'])) {
    $q = $db->prepare("SELECT v FROM settings WHERE k = 'label_ai' FOR UPDATE"); $q->execute(); $j = json_decode((string)$q->fetchColumn(), true); if (!is_array($j)) $j = [];
    $j['share'] = true;
    $db->prepare("INSERT INTO settings (k, v) VALUES ('label_ai', ?) ON DUPLICATE KEY UPDATE v = VALUES(v)")->execute([json_encode($j, JSON_UNESCAPED_UNICODE)]);
    seed_audit($db, '網站設定：照片投稿開啟（代寫）', 'settings:label_ai', ['share' => $old['share']], ['share' => true]);
    $r['label_share'] = ['at' => date('Y-m-d H:i:s'), 'was' => $old['share'], 'label_on' => $old['on'], 'effective' => $old['on'] && $ready];
  }
  return $r;
}

try {
  // 這兩個會建表（隱含 COMMIT），要在交易外先做
  $db = app_db(); $old = label_settings($db); $ready = label_ready($db)['ok'];
  $seeds = require dirname(__DIR__) . '/inc/seeds.php'; $out = [];
  foreach ($seeds as $s) {
    $db->beginTransaction();
    try {
      $q = $db->prepare("SELECT v FROM settings WHERE k = 'seeds_done' FOR UPDATE"); $q->execute(); $done = json_decode((string)$q->fetchColumn(), true); if (!is_array($done)) $done = [];
      if (isset($done[$s['id']])) { $db->rollBack(); $out[] = ['id' => $s['id'], 'skipped' => '已經套用過（' . $done[$s['id']] . '）']; continue; }
      $r = seed_apply($db, $s, $old, $ready); $done[$s['id']] = date('Y-m-d H:i:s');
      $db->prepare("INSERT INTO settings (k, v) VALUES ('seeds_done', ?) ON DUPLICATE KEY UPDATE v = VALUES(v)")->execute([json_encode($done, JSON_UNESCAPED_UNICODE)]);
      $db->commit(); $out[] = $r;
    } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
  }
  echo json_encode(['result' => 'ok', 'seeds' => $out], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) { http_response_code(503); echo '{"error":"database"}'; }
