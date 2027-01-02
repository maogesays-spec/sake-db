<?php
// 資料庫 → 網站建置用的資料（格式與現在的 data/*.json 相同），以及資料庫備份。只讀，不改資料。
declare(strict_types=1);
require_once __DIR__ . '/inbox.php';

const BACKUP_TABLES = ['areas', 'breweries', 'brands', 'brand_extras', 'flavor_tags', 'flavor_charts', 'brand_tag_lists', 'brand_flavor_tags', 'rankings', 'ranking_areas', 'awards', 'sakes', 'shops', 'shop_brands', 'shop_suggestions', 'guides', 'guide_faqs', 'guide_brands', 'guide_related', 'guide_slug_history', 'settings', 'audit_log', 'messages', 'shop_private', 'id_links'];
const SETTINGS_SQL = 'CREATE TABLE IF NOT EXISTS settings (k VARCHAR(50) NOT NULL PRIMARY KEY, v MEDIUMTEXT NOT NULL, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

function drop_empty(array $r): array { return array_filter($r, function ($v) { return $v !== '' && $v !== null; }); }
function export_bundle(PDO $db): array {
  $all = function (string $sql) use ($db): array { return $db->query($sql)->fetchAll(); };
  $C = ['copyright' => 'Sakenowa']; $F = [];
  $F['areas'] = $C + ['areas' => $all('SELECT id, name, zh FROM areas WHERE seq IS NOT NULL ORDER BY seq')];
  // 沒有 Sakenowa 對應的（自建）加 own: true：網站不顯示評分、排名、風味區塊（欄位由 ids_ready 在交易外先補上）
  $own = function (array $l): array { return array_map(function ($r) { $o = (int)$r['own'] === 1; unset($r['own']); return $o ? $r + ['own' => true] : $r; }, $l); };
  $F['breweries'] = $C + ['breweries' => $own($all('SELECT id, name, area_id AS areaId, zh, (sakenowa_id IS NULL) AS own FROM breweries WHERE seq IS NOT NULL ORDER BY seq'))];
  $F['brands'] = $C + ['brands' => $own($all('SELECT id, name, brewery_id AS breweryId, zh, (sakenowa_id IS NULL) AS own FROM brands WHERE seq IS NOT NULL ORDER BY seq'))];
  $F['flavor-tags'] = $C + ['tags' => $all('SELECT id, tag, zh FROM flavor_tags WHERE seq IS NOT NULL ORDER BY seq')];
  $F['flavor-charts'] = $C + ['flavorCharts' => $all('SELECT brand_id AS brandId, f1, f2, f3, f4, f5, f6 FROM flavor_charts WHERE seq IS NOT NULL ORDER BY seq')];
  $t = []; foreach ($all('SELECT brand_id, tag_id FROM brand_flavor_tags ORDER BY brand_id, pos') as $r) $t[$r['brand_id']][] = (int)$r['tag_id'];
  $l = []; foreach ($all('SELECT brand_id FROM brand_tag_lists WHERE seq IS NOT NULL ORDER BY seq') as $r) $l[] = ['brandId' => (int)$r['brand_id'], 'tagIds' => $t[$r['brand_id']] ?? []];
  $F['brand-flavor-tags'] = $C + ['flavorTags' => $l];

  $yms = array_column($all('SELECT DISTINCT ym FROM ranking_areas ORDER BY ym DESC LIMIT 2'), 'ym');
  $month = function (string $ym) use ($db): array {
    $g = []; $q = $db->prepare('SELECT area_id, rank_no, score, brand_id FROM rankings WHERE ym = ? ORDER BY area_id, seq'); $q->execute([$ym]);
    foreach ($q as $r) $g[(int)$r['area_id']][] = ['rank' => (int)$r['rank_no'], 'score' => (float)$r['score'], 'brandId' => (int)$r['brand_id']];
    $q = $db->prepare('SELECT area_id FROM ranking_areas WHERE ym = ? ORDER BY seq'); $q->execute([$ym]); $a = [];
    foreach ($q as $r) $a[] = ['areaId' => (int)$r['area_id'], 'ranking' => $g[(int)$r['area_id']] ?? []];
    return ['yearMonth' => $ym, 'overall' => $g[-1] ?? [], 'areas' => $a];
  };
  if (!$yms) throw new RuntimeException('沒有排名資料');
  $F['rankings'] = $C + $month((string)$yms[0]);
  if (isset($yms[1])) $F['rankings-prev'] = $month((string)$yms[1]);
  $m = []; foreach ($all('SELECT ym, rank_no, brand_id, score FROM rankings WHERE area_id = -1 ORDER BY ym, seq') as $r) { $k = (string)$r['ym']; if (count($m[$k] ?? []) < 100) $m[$k][] = [(int)$r['rank_no'], (int)$r['brand_id'], round((float)$r['score'], 3)]; }
  $F['rankings-history'] = ['months' => (object)array_slice($m, -120, null, true)];

  $F['awards'] = ['awards' => array_map('drop_empty', $all('SELECT competition, award, year, brand, product, brewery, prefecture, category, source, note, brand_zh, brewery_zh, brand_id AS brandId FROM awards ORDER BY seq'))];
  $F['brands-extra'] = ['items' => array_map('drop_empty', $all('SELECT brand_id AS brandId, image, image_credit AS imageCredit, description, source, tw_price AS twPrice, tw_avail AS twAvail FROM brand_extras ORDER BY seq'))];
  // 毛哥評論只在「有寫＋開關打開」時匯出；關掉的不會出現在網站資料裡（匯出在唯讀交易中，不在這裡改資料表）
  $layer = (bool)$db->query("SHOW COLUMNS FROM sakes LIKE 'comment_on'")->fetch();
  // 網站設定的「顯示毛哥評論」總開關沒打開時，評論一律不匯出
  try { $site = json_decode((string)($db->query("SELECT v FROM settings WHERE k = 'site'")->fetchColumn() ?: '{}'), true); } catch (Throwable $e) { $site = null; }
  $cmt = $layer && is_array($site) && ($site['showMaogeComment'] ?? false) === true;
  $F['sakes'] = ['items' => array_map(function ($r) { return ['featured' => (bool)$r['featured']] + drop_empty($r); }, $all('SELECT id, brand_id AS brandId, name, ' . ($db->query("SHOW COLUMNS FROM sakes LIKE 'jan'")->fetch() ? 'jan, ' : '') . 'grade, score, polish, price, tasted_on AS date, featured, notes, image, video'
    . ($layer ? ', abv, ml, rice, summary' . ($cmt ? ", IF(comment_on = 1, comment, '') AS comment" : '') : '')
    . ($db->query("SHOW COLUMNS FROM sakes LIKE 'source'")->fetch() ? ', smv, acidity, yeast, source' : '')
    . ($db->query("SHOW COLUMNS FROM sakes LIKE 'name_ja'")->fetch() ? ', name_ja AS nameJa, image_by AS imageBy' : '') . ' FROM sakes'
    . ($db->query("SHOW COLUMNS FROM sakes LIKE 'status'")->fetch() ? " WHERE status = 'live'" : '') . ' ORDER BY seq'))]; // 待覆核的草稿不上網站
  // 店家只讀 public_shops：未審核、退回、鎖住的店和不公開的電話都不會輸出
  $b = $sl = [];
  foreach ($all('SELECT sb.* FROM shop_brands sb JOIN public_shops p ON p.id = sb.shop_id ORDER BY sb.shop_id, sb.pos') as $r) {
    $b[$r['shop_id']][] = (int)$r['brand_id'];
    if ($x = slot_of($r)) $sl[$r['shop_id']][] = ['brandId' => (int)$r['brand_id'], 'order' => $x[0], 'sponsored' => $x[1]];
  }
  $s = [];
  foreach ($all('SELECT id, date_from AS `from`, date_until AS `until`, name, type, city, address, url, phone, geo_text AS geo, note, tier, sort_order AS `order`, intro, image FROM public_shops ORDER BY seq') as $r) {
    $ids = implode(',', $b[$r['id']] ?? []); $x = $sl[$r['id']] ?? []; unset($r['id']); $s[] = ['enabled' => true] + drop_empty($r) + ['brandIds' => $ids] + ($x ? ['slots' => $x] : []); // 沒設定版位的店，輸出和以前完全一樣
  }
  $F['shops'] = ['shops' => $s];
  // 網站設定、廣告、店家方案：後台還沒存過（或還沒有這個資料表）時不輸出，建置時沿用 GitHub 上的檔案
  try { foreach ($all("SELECT k, v FROM settings WHERE k IN ('site', 'ads', 'shop-plans') ORDER BY k") as $r) $F[$r['k']] = json_decode($r['v'], true, 32, JSON_THROW_ON_ERROR); }
  catch (PDOException $e) { if ($e->getCode() !== '42S02') throw $e; }

  $sub = function (string $t, string $c) use ($all): array { $o = []; foreach ($all("SELECT guide_id, $c FROM $t ORDER BY guide_id, pos") as $r) { $k = $r['guide_id']; unset($r['guide_id']); $o[$k][] = $r; } return $o; };
  $fq = $sub('guide_faqs', 'q, a'); $gb = $sub('guide_brands', 'brand_id'); $gr = $sub('guide_related', 'related_id'); $G = [];
  foreach ($all('SELECT id, title, slug AS url, category, status, publish_at, date_text AS date, updated_text AS updated, summary, cover, cover_alt, seo_title, seo_description, author, ranking, body FROM guides ORDER BY id') as $r) {
    $r['ranking'] = (bool)$r['ranking']; $r['faq'] = $fq[$r['id']] ?? []; $r['brands'] = implode(',', array_column($gb[$r['id']] ?? [], 'brand_id')); $r['related'] = array_column($gr[$r['id']] ?? [], 'related_id'); $G[] = $r;
  }
  $red = []; foreach ($all('SELECT old_slug, guide_id FROM guide_slug_history ORDER BY old_slug') as $r) $red[$r['old_slug']] = $r['guide_id'];
  return ['format' => 'sakego-export-1', 'created' => gmdate('c'), 'files' => $F, 'guides' => $G, 'redirects' => (object)$red];
}
function export_json(PDO $db): string {
  ids_ready($db); // 改資料表要在交易外
  $db->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ'); $db->beginTransaction(); // 匯出期間有人存檔也不會讀到一半
  try { $x = export_bundle($db); } finally { $db->rollBack(); }
  return json_encode($x, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
}

// ---- 備份 ----
function sql_value(PDO $db, $v): string {
  if ($v === null) return 'NULL';
  if (is_int($v)) return (string)$v;
  if (is_float($v)) return json_encode($v, JSON_THROW_ON_ERROR); // 保留完整小數
  return $db->quote((string)$v);
}
function table_inserts(PDO $db, string $table, string $into): Generator {
  $rows = []; $cols = '';
  foreach ($db->query("SELECT * FROM `$table`") as $r) {
    if ($cols === '') $cols = '`' . implode('`,`', array_keys($r)) . '`';
    $rows[] = '(' . implode(',', array_map(function ($v) use ($db) { return sql_value($db, $v); }, array_values($r))) . ')';
    if (count($rows) === 300) { yield "INSERT INTO `$into` ($cols) VALUES\n" . implode(",\n", $rows); $rows = []; }
  }
  if ($rows) yield "INSERT INTO `$into` ($cols) VALUES\n" . implode(",\n", $rows);
}
// 資料表結構：備份可以匯入全新的空資料庫；已經有的資料表不會動。管理員帳號只有結構，沒有內容
function schema_sql(PDO $db): string {
  $o = $v = '';
  foreach ($db->query('SHOW FULL TABLES')->fetchAll(PDO::FETCH_NUM) as [$n, $type]) {
    if ($type !== 'VIEW') { $o .= preg_replace(['/^CREATE TABLE /', '/ AUTO_INCREMENT=\d+/'], ['CREATE TABLE IF NOT EXISTS ', ''], (string)$db->query("SHOW CREATE TABLE `$n`")->fetch(PDO::FETCH_NUM)[1]) . ";\n"; continue; }
    try { $v .= preg_replace('/^CREATE .*?VIEW /', 'CREATE OR REPLACE SQL SECURITY INVOKER VIEW ', (string)$db->query("SHOW CREATE VIEW `$n`")->fetch(PDO::FETCH_NUM)[1], 1) . ";\n"; }
    catch (PDOException $e) { $v .= "-- 沒有權限讀取檢視表 $n\n"; }
  }
  return $o . $v;
}
// 還原方式：在 phpMyAdmin 選同一個資料庫 → 匯入這個檔案（會用備份內容取代現有資料；管理員帳號不受影響）
function backup_sql(PDO $db): string {
  $db->exec(SETTINGS_SQL); $db->exec(MSG_SQL); $db->exec(PRIVATE_SQL); ids_ready($db);
  $o = "-- 杉玉錄資料庫備份 " . gmdate('Y-m-d H:i:s') . " UTC\n-- 匯入後會用備份內容取代現有資料（管理員帳號不含在內）\nSET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\n" . schema_sql($db) . "START TRANSACTION;\n";
  $db->beginTransaction();
  try {
    foreach (array_reverse(BACKUP_TABLES) as $t) $o .= "DELETE FROM `$t`;\n";
    foreach (BACKUP_TABLES as $t) foreach (table_inserts($db, $t, $t) as $q) $o .= $q . ";\n";
  } finally { $db->rollBack(); }
  return $o . "COMMIT;\nSET FOREIGN_KEY_CHECKS=1;\n";
}
// 還原演練：把備份內容寫進暫時資料表再逐列比對，不碰正式的資料表；連線結束後自動消失
function restore_drill(PDO $db): array {
  $bad = []; $n = 0; $db->exec(SETTINGS_SQL); $db->exec(MSG_SQL); $db->exec(PRIVATE_SQL); ids_ready($db);
  $sum = function (string $t) use ($db): array { $h = []; foreach ($db->query("SELECT * FROM `$t`") as $r) $h[] = hash('sha256', json_encode(array_values($r), JSON_THROW_ON_ERROR)); sort($h); return $h; };
  foreach (BACKUP_TABLES as $t) {
    $db->exec("CREATE TEMPORARY TABLE `drill_$t` LIKE `$t`");
    foreach (table_inserts($db, $t, "drill_$t") as $q) $db->exec($q);
    $a = $sum($t); if ($a !== $sum("drill_$t")) $bad[] = $t; $n += count($a);
    $db->exec("DROP TEMPORARY TABLE `drill_$t`");
  }
  return [$bad, $n];
}
