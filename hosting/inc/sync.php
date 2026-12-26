<?php
// 每月／每日同步 Sakenowa 資料：先完整檢查，再一次寫入；任何一項不合格就全部不寫，資料庫維持原狀。
// 只更新銘柄、酒造、地區、風味、排名；店家、得獎、專欄、銘柄補充與審核結果都不會動。
declare(strict_types=1);
require_once __DIR__ . '/export.php';

// 網站內容的版本碼：資料有變才會變，用來決定要不要重建網站
function json_rev(string $json): string { $x = json_decode($json, true, 512, JSON_THROW_ON_ERROR); unset($x['created']); return hash('sha256', json_encode($x, JSON_THROW_ON_ERROR)); }
function data_rev(PDO $db): string { return json_rev(export_json($db)); }

function core_check(PDO $db, array $x, string $maxYm): void {
  $bad = function (string $m) { throw new DomainException($m); };
  $need = ['areas' => ['areas', 'areas'], 'breweries' => ['breweries', 'breweries'], 'brands' => ['brands', 'brands'], 'flavor-tags' => ['tags', 'flavor_tags'], 'flavor-charts' => ['flavorCharts', 'flavor_charts'], 'brand-flavor-tags' => ['flavorTags', 'brand_tag_lists']];
  $id = function ($v) { return is_int($v) && $v >= 0 && $v < 1000000000; };
  $s = function ($v, int $n) { return is_string($v) && mb_strlen($v, 'UTF-8') <= $n; };
  foreach ($need as $f => [$k, $t]) {
    $l = $x[$f][$k] ?? null; if (!is_array($l) || !$l) $bad("$f 沒有資料");
    // 筆數比現在少 5% 以上，多半是來源異常
    $n = (int)$db->query("SELECT COUNT(*) FROM $t WHERE seq IS NOT NULL")->fetchColumn(); if (count($l) < $n * 0.95) $bad("$f 筆數異常：" . count($l) . "，目前 $n");
    $c = in_array($f, ['flavor-charts', 'brand-flavor-tags'], true) ? 'brandId' : 'id'; $seen = [];
    foreach ($l as $r) { if (!is_array($r) || !$id($r[$c] ?? null) || isset($seen[$r[$c]])) $bad("$f 編號錯誤或重複"); $seen[$r[$c]] = 1; }
    $ids[$f] = $seen;
  }
  foreach ($x['areas']['areas'] as $r) if (!$s($r['name'] ?? null, 100) || !$s($r['zh'] ?? null, 100)) $bad('地區名稱錯誤');
  foreach ($x['breweries']['breweries'] as $r) if (!$s($r['name'] ?? null, 200) || !$s($r['zh'] ?? null, 200) || !$id($r['areaId'] ?? null) || !isset($ids['areas'][$r['areaId']])) $bad('酒造資料錯誤：' . $r['id']);
  foreach ($x['brands']['brands'] as $r) if (!$s($r['name'] ?? null, 200) || !$s($r['zh'] ?? null, 200) || !$id($r['breweryId'] ?? null) || !isset($ids['breweries'][$r['breweryId']])) $bad('銘柄資料錯誤：' . $r['id']);
  foreach ($x['flavor-tags']['tags'] as $r) if (!$s($r['tag'] ?? null, 100) || !$s($r['zh'] ?? null, 100)) $bad('風味標籤錯誤');
  foreach ($x['flavor-charts']['flavorCharts'] as $r) foreach (['f1', 'f2', 'f3', 'f4', 'f5', 'f6'] as $k) if (!is_int($r[$k] ?? null) && !is_float($r[$k] ?? null)) $bad('風味圖數值錯誤');
  foreach ($x['brand-flavor-tags']['flavorTags'] as $r) { if (!is_array($r['tagIds'] ?? null)) $bad('銘柄標籤錯誤'); foreach ($r['tagIds'] as $t) if (!$id($t)) $bad('銘柄標籤錯誤'); }
  $R = $x['rankings'] ?? null; $ym = (string)($R['yearMonth'] ?? '');
  if (!preg_match('/^\d{4}(0[1-9]|1[0-2])$/', $ym) || $ym > $maxYm) $bad('排名月份錯誤：' . mb_substr($ym, 0, 10));
  $cur = (string)$db->query('SELECT MAX(ym) FROM ranking_areas')->fetchColumn(); if ($ym < $cur) $bad("排名月份比目前舊：$ym，目前 $cur");
  if (!is_array($R['overall'] ?? null) || count($R['overall']) < 50 || !is_array($R['areas'] ?? null) || count($R['areas']) < 40) $bad('排名筆數異常');
  $lists = [$R['overall']]; $sa = [];
  foreach ($R['areas'] as $a) { if (!$id($a['areaId'] ?? null) || isset($sa[$a['areaId']]) || !isset($ids['areas'][$a['areaId']]) || !is_array($a['ranking'] ?? null)) $bad('地區排名錯誤'); $sa[$a['areaId']] = 1; $lists[] = $a['ranking']; }
  $miss = $all = 0; // 來源的排名本來就有少數銘柄（約 2%）不在銘柄清單，網站會略過；超過 5% 才算異常
  foreach ($lists as $l) { $sb = []; foreach ($l as $r) { if (!$id($r['rank'] ?? null) || !(is_int($r['score'] ?? null) || is_float($r['score'] ?? null)) || !$id($r['brandId'] ?? null) || isset($sb[$r['brandId']])) $bad('排名資料錯誤'); $sb[$r['brandId']] = 1; $all++; if (!isset($ids['brands'][$r['brandId']])) $miss++; } }
  if ($miss > $all * 0.05) $bad("排名有太多不存在的銘柄：$miss／$all");
}
// 回傳 unchanged 或 updated。$inside：寫入後、確認前執行（演練用）；$commit=false 會全部復原
function core_import(PDO $db, array $x, string $who, bool $commit = true, ?string $maxYm = null, ?callable $inside = null): string {
  core_check($db, $x, $maxYm ?? gmdate('Ym', time() + 9 * 3600));
  if ((int)$db->query("SELECT GET_LOCK('sakego_import', 5)")->fetchColumn() !== 1) throw new DomainException('另一個更新正在進行');
  try {
    $put = function (string $table, array $cols, array $rows, array $upd) use ($db) {
      foreach (array_chunk($rows, 400) as $c) {
        $v = array_map(function ($r) use ($db) { return '(' . implode(',', array_map(function ($a) use ($db) { return sql_value($db, $a); }, $r)) . ')'; }, $c);
        $db->exec("INSERT INTO $table (" . implode(',', $cols) . ') VALUES ' . implode(',', $v) . ($upd ? ' ON DUPLICATE KEY UPDATE ' . implode(',', array_map(function ($u) { return "$u=VALUES($u)"; }, $upd)) : ''));
      }
    };
    $before = data_rev($db);
    $db->beginTransaction();
    try {
      foreach (['areas', 'breweries', 'brands', 'flavor_tags', 'flavor_charts', 'brand_tag_lists'] as $t) $db->exec("UPDATE $t SET seq = NULL"); // 來源已移除的資料保留紀錄，但不輸出
      $m = function (array $l, callable $f): array { $o = []; foreach (array_values($l) as $i => $r) $o[] = $f($r, $i); return $o; };
      $put('areas', ['id', 'seq', 'name', 'zh'], $m($x['areas']['areas'], function ($r, $i) { return [$r['id'], $i, $r['name'], $r['zh']]; }), ['seq', 'name', 'zh']);
      $put('breweries', ['id', 'seq', 'area_id', 'name', 'zh'], $m($x['breweries']['breweries'], function ($r, $i) { return [$r['id'], $i, $r['areaId'], $r['name'], $r['zh']]; }), ['seq', 'area_id', 'name', 'zh']);
      $put('brands', ['id', 'seq', 'brewery_id', 'name', 'zh'], $m($x['brands']['brands'], function ($r, $i) { return [$r['id'], $i, $r['breweryId'], $r['name'], $r['zh']]; }), ['seq', 'brewery_id', 'name', 'zh']);
      $put('flavor_tags', ['id', 'seq', 'tag', 'zh'], $m($x['flavor-tags']['tags'], function ($r, $i) { return [$r['id'], $i, $r['tag'], $r['zh']]; }), ['seq', 'tag', 'zh']);
      $put('flavor_charts', ['brand_id', 'seq', 'f1', 'f2', 'f3', 'f4', 'f5', 'f6'], $m($x['flavor-charts']['flavorCharts'], function ($r, $i) { return [$r['brandId'], $i, $r['f1'], $r['f2'], $r['f3'], $r['f4'], $r['f5'], $r['f6']]; }), ['seq', 'f1', 'f2', 'f3', 'f4', 'f5', 'f6']);
      $L = $x['brand-flavor-tags']['flavorTags'];
      $put('brand_tag_lists', ['brand_id', 'seq'], $m($L, function ($r, $i) { return [$r['brandId'], $i]; }), ['seq']);
      $t = []; foreach ($L as $r) foreach (array_values($r['tagIds']) as $i => $g) $t[] = [$r['brandId'], $i, $g];
      $db->exec('DELETE FROM brand_flavor_tags'); $put('brand_flavor_tags', ['brand_id', 'pos', 'tag_id'], $t, []);
      $R = $x['rankings']; $ym = (string)$R['yearMonth']; $q = [];
      foreach (['rankings', 'ranking_areas'] as $k) $db->prepare("DELETE FROM $k WHERE ym = ?")->execute([$ym]); // 只換同一個月，舊月份保留
      foreach (array_merge([['areaId' => -1, 'ranking' => $R['overall']]], $R['areas']) as $a) foreach (array_values($a['ranking']) as $i => $r) $q[] = [$ym, $a['areaId'], $i, $r['rank'], $r['brandId'], $r['score']];
      $put('rankings', ['ym', 'area_id', 'seq', 'rank_no', 'brand_id', 'score'], $q, []);
      $put('ranking_areas', ['ym', 'area_id', 'seq'], $m($R['areas'], function ($a, $i) use ($ym) { return [$ym, $a['areaId'], $i]; }), []);
      $xb = export_bundle($db); $after = json_rev(json_encode($xb, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
      if ($inside) $inside($xb);
      $same = $after === $before;
      if ($commit && !$same) {
        $db->prepare('INSERT INTO audit_log (username, action, target, before_json, after_json) VALUES (?,?,?,?,?)')->execute([$who, '同步 Sakenowa', 'ym:' . $ym, json_encode(['rev' => substr($before, 0, 12)]), json_encode(['rev' => substr($after, 0, 12), 'brands' => count($x['brands']['brands'])])]);
        $db->commit();
      } else $db->rollBack();
      return $same ? 'unchanged' : 'updated';
    } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
  } finally { $db->query("SELECT RELEASE_LOCK('sakego_import')")->fetchColumn(); }
}
// 給自動更新用的金鑰檢查；沒有設定 sync_key 時，匯出與匯入網址完全關閉
function sync_auth(string $method): void {
  ini_set('display_errors', '0'); header('Cache-Control: no-store'); header('X-Robots-Tag: noindex'); header('X-Content-Type-Options: nosniff');
  $want = (string)(app_config()['sync_key'] ?? ''); $got = (string)($_SERVER['HTTP_X_SYNC_KEY'] ?? '');
  if (strlen($want) < 32) { http_response_code(404); exit; }
  if (!hash_equals(hash('sha256', $want), hash('sha256', $got))) { usleep(300000); http_response_code(401); exit; }
  if (($_SERVER['REQUEST_METHOD'] ?? '') !== $method) { header('Allow: ' . $method); http_response_code(405); exit; }
  header('Content-Type: application/json; charset=utf-8'); @ini_set('memory_limit', '256M'); @set_time_limit(120);
}
