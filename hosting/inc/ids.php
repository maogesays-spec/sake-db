<?php
// 銘柄、酒造的比對與建檔（規則：2027-01-02《銘柄／酒造編號與外部對照規則》）
// 1. 完全比對（酒造日文名＋銘柄日文名，同縣）才自動對應；人工確認過的對照（id_alias）也算完全比對
// 2. 只有正規化後相同（全半形、空白、新舊字體）→ 疑似同筆：暫停，等人工確認，不自動合併
// 3. 都對不到 → 建新的銘柄（酒造也對不到就建新酒造），Sakenowa 編號留空，列進未對應清單
declare(strict_types=1);

const ID_PENDING_SQL = "CREATE TABLE IF NOT EXISTS id_pending (id INT NOT NULL AUTO_INCREMENT PRIMARY KEY, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, status VARCHAR(10) NOT NULL DEFAULT 'pending', src VARCHAR(10) NOT NULL, batch VARCHAR(100) NOT NULL DEFAULT '', line INT NOT NULL DEFAULT 0, gkey CHAR(64) NOT NULL, area_id INT NULL, brewery VARCHAR(200) NOT NULL, brand VARCHAR(200) NOT NULL, brand_zh VARCHAR(200) NOT NULL, brewery_zh VARCHAR(200) NOT NULL, cands VARCHAR(500) NOT NULL, wcands VARCHAR(500) NOT NULL, row_json TEXT NOT NULL, done_by VARCHAR(100) NOT NULL DEFAULT '', done_at DATETIME NULL, KEY (status, gkey)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
const ID_ALIAS_SQL = "CREATE TABLE IF NOT EXISTS id_alias (area_id INT NOT NULL, brew_key VARCHAR(200) NOT NULL, brand_key VARCHAR(200) NOT NULL, brand_id INT NOT NULL, username VARCHAR(100) NOT NULL, at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (area_id, brew_key, brand_key)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

function id_tables(PDO $db): void { ids_ready($db); $db->exec(ID_PENDING_SQL); $db->exec(ID_ALIAS_SQL); }

// 縣名 → 地區編號（山口縣、山口県、山口 都可以）；空白回 null，看不懂回 0
function id_area(PDO $db, string $pref): ?int {
  $p = sake_norm((string)preg_replace('/[都道府県縣]$/u', '', trim($pref))); if ($p === '') return null;
  foreach ($db->query('SELECT id, name, zh FROM areas WHERE seq IS NOT NULL') as $a) foreach ([$a['name'], $a['zh']] as $n) if (sake_norm((string)preg_replace('/[都道府県縣]$/u', '', $n)) === $p) return (int)$a['id'];
  return 0;
}
function id_all(PDO $db, bool $fresh = false): array {
  static $c = null; if ($c !== null && !$fresh) return $c;
  $c = ['b' => $db->query('SELECT b.id, b.name, b.zh, b.brewery_id wid, w.name wn, w.zh wz, w.area_id aid, a.zh az FROM brands b JOIN breweries w ON w.id = b.brewery_id JOIN areas a ON a.id = w.area_id WHERE b.seq IS NOT NULL AND b.merged_into IS NULL')->fetchAll(),
        'w' => $db->query('SELECT w.id, w.name, w.zh, w.area_id aid, a.zh az FROM breweries w JOIN areas a ON a.id = w.area_id WHERE w.seq IS NOT NULL AND w.merged_into IS NULL')->fetchAll()];
  return $c;
}
function id_group_key(?int $area, string $brew, string $brand): string { return hash('sha256', (int)$area . "\n" . id_key($brew) . "\n" . id_key($brand)); }

// 一列資料（銘柄、銘柄中文、酒造、酒造中文、縣）→
//   ['brand' => 編號] 對到了／['hold' => [銘柄候選], 'wcands' => [酒造候選]] 疑似同筆／['new' => 酒造編號或 0] 要建新銘柄／['fail' => 原因]
function id_match(PDO $db, string $brand, string $brandZh, string $brew, string $brewZh, string $pref): array {
  $area = id_area($db, $pref); if ($area === 0) return ['fail' => '看不懂縣「' . $pref . '」'];
  $nk = array_values(array_filter(array_unique([id_key($brand), id_key($brandZh)]), 'strlen')); if (!$nk) return ['fail' => '銘柄是空白'];
  $wk = array_values(array_filter(array_unique([id_key($brew), id_key($brewZh)]), 'strlen'));
  $all = id_all($db);
  // 人工確認過的對照
  if ($wk) { $q = $db->prepare('SELECT a.brand_id FROM id_alias a JOIN brands b ON b.id = a.brand_id AND b.merged_into IS NULL WHERE a.area_id = ? AND a.brew_key = ? AND a.brand_key = ?'); $q->execute([(int)$area, $wk[0], $nk[0]]); if ($x = $q->fetchColumn()) return ['brand' => (int)$x]; }
  $inArea = function (array $r) use ($area) { return $area === null || (int)$r['aid'] === $area; };
  $wEq = function (array $r, string $n, string $z) use ($wk) { return $wk && (in_array(id_key($n), $wk, true) || in_array(id_key($z), $wk, true)); };
  // 完全比對：酒造（同縣）＋銘柄都一字不差
  $ex = array_values(array_filter($all['b'], function ($r) use ($nk, $wEq, $inArea) { return $inArea($r) && $wEq($r, $r['wn'], $r['wz']) && (in_array(id_key($r['name']), $nk, true) || in_array(id_key($r['zh']), $nk, true)); }));
  if (count($ex) === 1) return ['brand' => (int)$ex[0]['id']];
  if (count($ex) > 1) return ['fail' => '同一個酒造有 ' . count($ex) . ' 個同名銘柄（編號 ' . implode('、', array_column($ex, 'id')) . '），請人工處理'];
  // 疑似同筆：銘柄名正規化後相同（不論酒造）
  $nn = array_values(array_filter(array_unique(array_map('sake_norm', $nk)), 'strlen'));
  $sus = array_values(array_filter($all['b'], function ($r) use ($nn) { return in_array(sake_norm($r['name']), $nn, true) || in_array(sake_norm($r['zh']), $nn, true); }));
  // 要建新銘柄：先找酒造
  if (!$wk) return $sus ? ['hold' => array_map('intval', array_column($sus, 'id')), 'wcands' => []] : ['fail' => '要建新銘柄，請填酒造'];
  $wx = array_values(array_filter($all['w'], function ($r) use ($wEq, $inArea) { return $inArea($r) && $wEq($r, $r['name'], $r['zh']); }));
  $wn = array_values(array_filter(array_unique(array_map('sake_norm', $wk)), 'strlen'));
  $ws = count($wx) === 1 ? [] : array_values(array_filter($all['w'], function ($r) use ($wn, $inArea) { return $inArea($r) && (in_array(sake_norm($r['name']), $wn, true) || in_array(sake_norm($r['zh']), $wn, true)); }));
  if ($sus || count($wx) > 1 || $ws) return ['hold' => array_map('intval', array_column($sus, 'id')), 'wcands' => array_map('intval', array_column(count($wx) > 1 ? $wx : $ws, 'id'))];
  if (count($wx) === 1) return ['new' => (int)$wx[0]['id']];
  if ($area === null) return ['fail' => '要建新酒造，請填縣'];
  return ['new' => 0];
}

function id_next_seq(PDO $db, string $t): int { return (int)$db->query("SELECT COALESCE(MAX(seq), -1) + 1 FROM `$t`")->fetchColumn(); }
// 建新酒造／銘柄：杉玉錄自己的編號（900001 起），Sakenowa 編號留空
function id_new_brewery(PDO $db, string $name, string $zh, int $area, string $src, string $me): int {
  $id = own_next_id($db, 'breweries');
  $db->prepare('INSERT INTO breweries (id, seq, area_id, name, zh, sakenowa_id, source) VALUES (?,?,?,?,?,NULL,?)')->execute([$id, id_next_seq($db, 'breweries'), $area, $name, $zh !== '' ? $zh : $name, $src]);
  $db->prepare("INSERT INTO id_links (kind, own_id, sakenowa_id, action, username, note) VALUES ('brewery', ?, NULL, 'create', ?, ?)")->execute([$id, $me, ID_SOURCES[$src] ?? $src]);
  return $id;
}
function id_new_brand(PDO $db, string $name, string $zh, int $brewery, string $src, string $me): int {
  $id = own_next_id($db, 'brands');
  $db->prepare('INSERT INTO brands (id, seq, brewery_id, name, zh, sakenowa_id, source) VALUES (?,?,?,?,?,NULL,?)')->execute([$id, id_next_seq($db, 'brands'), $brewery, $name, $zh !== '' ? $zh : $name, $src]);
  $db->prepare("INSERT INTO id_links (kind, own_id, sakenowa_id, action, username, note) VALUES ('brand', ?, NULL, 'create', ?, ?)")->execute([$id, $me, ID_SOURCES[$src] ?? $src]);
  id_all($db, true);
  return $id;
}
