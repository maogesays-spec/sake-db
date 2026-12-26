<?php
// API 與 LINE 的資料來源。回傳的陣列結構和原本的 _data/data.php 完全相同。
// - 銘柄、酒造、排名等：data.php（由資料庫匯出後建置的快照）
// - 店家：即時讀資料庫的 public_shops（只有審核通過、已上架、沒有鎖住的店）
// - 資料庫連不上：改用最後一次正常的店家清單；從來沒有成功過才用 data.php 內的店家
declare(strict_types=1);
require_once __DIR__ . '/db.php';

const SHOP_TYPES = ['酒舖', '網路商店', '餐廳・居酒屋', '進口商・代理商'];
const SHOP_TIERS = ['精選', '推薦', '免費'];
const TW_CITIES = ['臺北市', '新北市', '基隆市', '桃園市', '新竹市', '新竹縣', '苗栗縣', '臺中市', '彰化縣', '南投縣', '雲林縣', '嘉義市', '嘉義縣', '臺南市', '高雄市', '屏東縣', '宜蘭縣', '花蓮縣', '臺東縣', '澎湖縣', '金門縣', '連江縣', '其他'];

// 與 app.js 的 geo() 相同：「緯度, 經度」，且必須在台灣範圍內
function parse_geo(string $v): ?array {
  if (!preg_match('/^\s*(-?\d{1,2}(?:\.\d+)?)\s*[,，]\s*(-?\d{2,3}(?:\.\d+)?)\s*$/u', $v, $m)) return null;
  $la = (float)$m[1]; $ln = (float)$m[2];
  return $la > 21 && $la < 27 && $ln > 118 && $ln < 123 ? [$la, $ln] : null;
}
// 單支銘柄的版位：[順序（沒填是 null）, 是否贊助]；兩個都沒設定回 null。資料表還沒有這兩欄時也是 null
function slot_of(array $r): ?array {
  $o = isset($r['sort_order']) ? (int)$r['sort_order'] : null; $s = !empty($r['sponsored']);
  return $o === null && !$s ? null : [$o, $s];
}
// 從資料庫讀公開店家，清理規則與 app.js 相同
function shops_from_db(PDO $db): array {
  $brands = $slots = [];
  foreach ($db->query('SELECT sb.* FROM shop_brands sb JOIN public_shops p ON p.id = sb.shop_id ORDER BY sb.shop_id, sb.pos') as $r) {
    $brands[(int)$r['shop_id']][] = (int)$r['brand_id'];
    if ($x = slot_of($r)) $slots[(int)$r['shop_id']][(int)$r['brand_id']] = $x;
  }
  $out = [];
  foreach ($db->query('SELECT * FROM public_shops ORDER BY seq') as $r) {
    if ((string)$r['name'] === '') continue;
    $g = parse_geo((string)$r['geo_text']);
    $type = (string)$r['type']; $city = (string)$r['city'];
    $out[] = [
      'name' => (string)$r['name'], 'type' => in_array($type, SHOP_TYPES, true) ? $type : '酒舖',
      'city' => in_array($city, TW_CITIES, true) ? $city : ($type === '網路商店' ? '' : '其他'),
      'address' => (string)$r['address'], 'url' => preg_match('#^https?://#', (string)$r['url']) ? (string)$r['url'] : '',
      'phone' => (string)preg_replace('/[^\d+\-() #轉]/u', '', (string)$r['phone']),
      'lat' => $g ? $g[0] : null, 'lng' => $g ? $g[1] : null,
      'tier' => in_array((string)$r['tier'], SHOP_TIERS, true) ? (string)$r['tier'] : '免費',
      'order' => $r['sort_order'] === null ? 999 : (int)$r['sort_order'],
      'from' => (string)($r['date_from'] ?? ''), 'until' => (string)($r['date_until'] ?? ''),
      'brandIds' => $brands[(int)$r['id']] ?? [], 'slots' => $slots[(int)$r['id']] ?? [],
    ];
  }
  return $out;
}
// 要標「贊助」：整家店的付費版位，或這支銘柄的贊助版位
function shop_paid(array $s, ?int $brand): bool { return $s['tier'] !== '免費' || ($brand !== null && !empty($s['slots'][$brand][1])); }
// 與 app.js 的 shopSort、brandShopSort 相同。有指定銘柄時先看：贊助 → 這支酒的人工順序；
// 其餘照原規則：版位 → 排序 → 網路商店在後 → 縣市 → 店名（中文筆畫）
function shop_sort(array $list, ?int $brand = null): array {
  $col = class_exists('Collator') ? new Collator('zh-Hant') : null;
  usort($list, function ($a, $b) use ($col, $brand) {
    if ($brand !== null) {
      $x = shop_paid($b, $brand) <=> shop_paid($a, $brand); if ($x) return $x;
      $x = ($a['slots'][$brand][0] ?? PHP_INT_MAX) <=> ($b['slots'][$brand][0] ?? PHP_INT_MAX); if ($x) return $x;
    }
    $x = array_search($a['tier'], SHOP_TIERS, true) <=> array_search($b['tier'], SHOP_TIERS, true);
    if ($x) return $x;
    $x = $a['order'] <=> $b['order']; if ($x) return $x;
    $x = ($a['type'] === '網路商店') <=> ($b['type'] === '網路商店'); if ($x) return $x;
    $ca = array_search($a['city'], TW_CITIES, true); $cb = array_search($b['city'], TW_CITIES, true);
    $x = ($ca === false ? -1 : $ca) <=> ($cb === false ? -1 : $cb); if ($x) return $x;
    return $col ? (int)$col->compare($a['name'], $b['name']) : strcmp($a['name'], $b['name']);
  });
  return $list;
}
// 把店家放進 $D 的兩個位置：各銘柄的 shops、全站的 shopsGeo
function with_shops(array $D, array $shops): array {
  $today = gmdate('Y-m-d', time() + 8 * 3600);
  $shops = array_values(array_filter($shops, function ($s) use ($today) {
    return ($s['from'] === '' || $s['from'] <= $today) && ($s['until'] === '' || $s['until'] >= $today);
  }));
  foreach ($D['brands'] as $id => $b) if ($b['shops']) $D['brands'][$id]['shops'] = [];
  $by = [];
  foreach ($shops as $s) foreach ($s['brandIds'] as $id) if (isset($D['brands'][$id])) $by[$id][] = $s;
  foreach ($by as $id => $list) {
    $o = [];
    foreach (shop_sort($list, (int)$id) as $s) $o[] = ['name' => $s['name'], 'type' => $s['type'], 'city' => $s['city'], 'address' => $s['address'], 'phone' => $s['phone'], 'url' => $s['url'], 'tier' => $s['tier'], 'sponsored' => shop_paid($s, (int)$id)];
    $D['brands'][$id]['shops'] = $o;
  }
  $D['shopsGeo'] = [];
  foreach ($shops as $s) {
    if ($s['lat'] === null) continue;
    $ids = [];
    foreach ($s['brandIds'] as $id) if (isset($D['brands'][$id])) $ids[] = $id;
    $D['shopsGeo'][] = ['name' => $s['name'], 'type' => $s['type'], 'city' => $s['city'], 'address' => $s['address'], 'url' => $s['url'], 'phone' => $s['phone'], 'lat' => (float)$s['lat'], 'lng' => (float)$s['lng'], 'tier' => $s['tier'], 'brands' => $ids, 'slots' => $s['slots'] ?? []];
  }
  $D['v'] .= '-' . substr(hash('sha256', (string)json_encode($shops)), 0, 8); // 店家一有變動，查詢快取就換新
  return $D;
}
// $mode 會寫入實際使用的來源：db（即時）、last（最後正常清單）、file（建置快照）
function load_data(?array $cfg = null, ?string &$mode = null): array {
  $D = require dirname(__DIR__) . '/api/_data/data.php';
  $last = dirname(__DIR__) . '/api/_data/shops-last.json';
  if ($cfg === null && !app_config()) { $mode = 'file'; return $D; } // 沒有設定檔＝不使用資料庫（退回舊版時用）
  try {
    $shops = shops_from_db(app_db($cfg));
    $json = (string)json_encode($shops, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    if (!is_file($last) || @file_get_contents($last) !== $json) {
      $tmp = $last . '.' . bin2hex(random_bytes(4));
      if (@file_put_contents($tmp, $json) !== false) @rename($tmp, $last);
    }
    $mode = 'db';
    return with_shops($D, $shops);
  } catch (Throwable $e) {
    $shops = is_file($last) ? json_decode((string)@file_get_contents($last), true) : null;
    if (is_array($shops)) { $mode = 'last'; return with_shops($D, $shops); }
    $mode = 'file';
    return $D;
  }
}
