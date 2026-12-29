<?php
// 杉玉錄 API 共用程式庫：查詢邏輯（index.php 的 HTTP 介面與 line.php 的 LINE webhook 共用）
// 相容 PHP 7.4 以上
declare(strict_types=1);

// 查詢結果：用例外帶出（HTTP 介面負責輸出與快取；LINE webhook 直接拿資料）
final class ApiResult extends Exception {
  public int $status; public array $body;
  public function __construct(int $status, array $body) { parent::__construct('api'); $this->status = $status; $this->body = $body; }
}
function out(int $status, array $body): void { throw new ApiResult($status, $body); }
function ok(array $body): void { throw new ApiResult(200, $body); }
function err(int $status, string $code, string $message): void { out($status, ['error' => ['code' => $code, 'message' => $message]]); }

// ---- 參數 ----
function q(string $k, int $max = 100): string {
  $v = $_GET[$k] ?? '';
  if (!is_string($v)) return '';
  $v = trim($v);
  if (!mb_check_encoding($v, 'UTF-8')) return '';
  $v = (string)preg_replace('/[\x00-\x1F\x7F]/u', '', $v);
  return mb_substr($v, 0, $max, 'UTF-8');
}
function intq(string $k, int $def, int $min, int $max): int {
  $v = q($k, 10);
  if ($v === '' || !preg_match('/^\d+$/', $v)) return $def;
  return max($min, min($max, (int)$v));
}

// ---- 工具 ----
// 與 scripts/build-api.mjs 的 fold() 相同：全形轉半形、片假名轉平假名、小寫、簡體與日文新字體轉繁體、去標點
function fold(string $s): string {
  global $D;
  $s = mb_convert_kana($s, 'aKVc', 'UTF-8');
  $s = mb_strtolower($s, 'UTF-8');
  $chars = preg_split('//u', $s, -1, PREG_SPLIT_NO_EMPTY) ?: [];
  $o = '';
  foreach ($chars as $c) $o .= $D['fold'][$c] ?? $c;
  return (string)preg_replace('/[\s・·.\-_\'’"“”「」『』()（）［］\[\]【】、，,。!！?？~～]+/u', '', $o);
}
function url(string $k, $id): string { global $D; return $D['site'] . $k . '/' . (string)$id . '/'; } // 酒款編號是字串（例 003338-001）
function place(int $breweryId): array {
  global $D;
  $w = $D['breweries'][$breweryId] ?? null;
  $a = $w ? ($D['areas'][$w['area']] ?? null) : null;
  return [
    'brewery' => $w ? ['id' => $breweryId, 'name_ja' => $w['ja'], 'name_zh' => $w['zh'], 'url' => url('brewery', $breweryId)] : null,
    'prefecture' => $a ? ['id' => $w['area'], 'name_ja' => $a['ja'], 'name_zh' => $a['zh'], 'url' => url('area', $w['area'])] : null,
  ];
}
function brief(int $id): array {
  global $D;
  $b = $D['brands'][$id];
  $p = place($b['brewery']);
  $maoge = null;
  foreach ($b['sakes'] as $s) { if ($s['score'] !== null && ($maoge === null || $s['score'] > $maoge)) $maoge = $s['score']; }
  return [
    'id' => $id, 'name_ja' => $b['ja'], 'name_zh' => $b['zh'],
    'brewery' => $p['brewery'], 'prefecture' => $p['prefecture'],
    'flavor_tags' => array_slice($b['tags'], 0, 6),
    'rank' => $b['rank'], 'score' => $b['score'], 'maoge_score' => $maoge,
    'url' => url('brand', $id),
  ];
}
// 中日文字詞的相似度（雙字元組 Dice 係數），給模糊搜尋用
function bigrams(string $s): array {
  $c = preg_split('//u', $s, -1, PREG_SPLIT_NO_EMPTY) ?: [];
  if (count($c) < 2) return $c;
  $g = [];
  for ($i = 0; $i < count($c) - 1; $i++) $g[] = $c[$i] . $c[$i + 1];
  return $g;
}
function dice(array $a, array $b): float {
  if (!$a || !$b) return 0.0;
  $hit = 0; $bb = array_count_values($b);
  foreach ($a as $g) { if (!empty($bb[$g])) { $hit++; $bb[$g]--; } }
  return 2 * $hit / (count($a) + count($b));
}

// ---- 路由：$seg 為路徑分段，參數從 $_GET 讀取；結果以 ApiResult 丟出 ----
function api_route(array $seg): void {
  global $D;
  // GET /api/ ：服務說明
  if (!$seg) {
    ok(['name' => '杉玉錄 API', 'version' => 'v1', 'docs' => $D['site'] . 'api/openapi.json',
      'endpoints' => ['/api/brands/search?q=&limit=5', '/api/brands/{id}', '/api/ranking?month=YYYY-MM&limit=20', '/api/pairing?food=',
        '/api/breweries/search?q=&limit=10', '/api/awards?year=YYYY', '/api/regions/{地區或縣}/brands?limit=20', '/api/shops/nearby?lat=&lng=&limit=3&brand='],
      'data_source' => 'Sakenowa（https://sakenowa.com）、杉玉錄整理的得獎紀錄與毛哥說評分']);
  }

  // GET /api/brands/search?q=&limit=5
  if ($seg === ['brands', 'search']) {
    $raw = q('q', 50);
    $limit = intq('limit', 5, 1, 20);
    $f = fold($raw);
    if ($f === '') ok(['query' => $raw, 'results' => []]);
    $hits = [];
    foreach ($D['search'] as $row) {
      [$id, $names, $brew] = $row;
      $s = 0;
      foreach (explode('|', $names) as $n) {
        if ($n === '') continue;
        if ($n === $f) $s = max($s, 100);
        elseif (strpos($n, $f) === 0) $s = max($s, 80);
        elseif (strpos($n, $f) !== false) $s = max($s, 60);
        // 「十四代龍泉」這類品牌名＋酒款名
        elseif (mb_strlen($n, 'UTF-8') >= 2 && strpos($f, $n) === 0) $s = max($s, 50 + mb_strlen($n, 'UTF-8'));
      }
      if ($s === 0 && $brew !== '' && strpos($brew, $f) !== false) $s = 40;
      if ($s > 0) $hits[$id] = $s;
    }
    // 找不到時改用模糊比對（錯字、少一個字）
    $fuzzy = false;
    if (!$hits && mb_strlen($f, 'UTF-8') >= 2) {
      $qg = bigrams($f);
      foreach ($D['search'] as $row) {
        $best = 0.0;
        foreach (explode('|', $row[1]) as $n) { if ($n !== '') $best = max($best, dice($qg, bigrams($n))); }
        if ($best >= 0.5) $hits[$row[0]] = (int)round($best * 50);
      }
      $fuzzy = (bool)$hits;
    }
    uksort($hits, function ($a, $b) use ($hits, $D) {
      if ($hits[$a] !== $hits[$b]) return $hits[$b] <=> $hits[$a];
      $ra = $D['brands'][$a]['rank'] ?? 9999; $rb = $D['brands'][$b]['rank'] ?? 9999;
      if ($ra !== $rb) return $ra <=> $rb;
      $aa = $D['brands'][$a]['area_rank'] ?? 9999; $ab = $D['brands'][$b]['area_rank'] ?? 9999;
      return $aa <=> $ab ?: $a <=> $b;
    });
    $res = [];
    foreach (array_slice(array_keys($hits), 0, $limit) as $id) $res[] = brief((int)$id) + ['match' => $hits[$id]]; // match：100 完全相同、80 開頭相同、60 包含、40 酒造名，模糊比對 25–50
    ok(['query' => $raw, 'fuzzy' => $fuzzy, 'results' => $res]);
  }

  // GET /api/brands/{id}
  if (count($seg) === 2 && $seg[0] === 'brands') {
    $id = preg_match('/^\d{1,9}$/', $seg[1]) ? (int)$seg[1] : 0;
    $b = $D['brands'][$id] ?? null;
    if (!$b) ok(['results' => []]);
    $r = brief($id);
    $chart = null;
    if ($b['chart']) {
      $c = $b['chart'];
      $chart = ['floral' => $c['f1'], 'mellow' => $c['f2'], 'heavy' => $c['f3'], 'mild' => $c['f4'], 'dry' => $c['f5'], 'light' => $c['f6'],
        'labels_zh' => ['floral' => '華麗', 'mellow' => '芳醇', 'heavy' => '厚重', 'mild' => '沉穩', 'dry' => '辛口', 'light' => '輕快'], 'scale' => '0～1'];
    }
    $pair = [];
    foreach ($b['foods'] as $name) {
      foreach ($D['pairing'] as $p) { if ($p['name'] === $name) $pair[] = ['food' => $name, 'principle' => $p['principle'], 'temperature' => $p['temp']]; }
    }
    $sakes = [];
    foreach ($b['sakes'] as $s) $sakes[] = $s + ['url' => url('sake', $s['id'])];
    ok(['results' => [$r + [
      'area_rank' => $b['area_rank'],
      'description' => $b['desc'],
      'tw_price_band' => $b['twPrice'] !== '' ? $b['twPrice'] : null,
      'tw_availability' => $b['twAvail'] !== '' ? $b['twAvail'] : null,
      'related_guides' => $b['guides'],
      'flavor_tags' => $b['tags'],
      'flavor_chart' => $chart,
      'awards' => $b['awards'],
      'maoge_reviews' => $sakes,
      'pairing' => $pair,
      'where_to_buy_tw' => $b['shops'],
      'score_note' => 'score／rank 為 Sakenowa 使用者打卡的人氣分數與全國排名（每月更新）；maoge_score 為毛哥說親自品飲的 100 分制評分',
    ]]]);
  }

  // GET /api/ranking?month=YYYY-MM&limit=20
  if ($seg === ['ranking']) {
    $m = q('month', 7);
    $limit = intq('limit', 20, 1, 100);
    $months = array_keys($D['months']);
    sort($months);
    $use = $m === '' ? $D['latest'] : $m;
    if (!isset($D['months'][$use])) ok(['month' => $m, 'available_months' => array_reverse($months), 'results' => []]);
    $res = [];
    foreach (array_slice($D['months'][$use], 0, $limit) as $row) {
      [$rank, $id, $score] = $row;
      if (!isset($D['brands'][$id])) continue;
      $b = $D['brands'][$id];
      $p = place($b['brewery']);
      $res[] = ['rank' => $rank, 'id' => $id, 'name_ja' => $b['ja'], 'name_zh' => $b['zh'], 'brewery' => $p['brewery'], 'prefecture' => $p['prefecture'], 'score' => $score, 'url' => url('brand', $id)];
    }
    ok(['month' => $use, 'available_months' => array_reverse($months), 'source' => 'Sakenowa 全國人氣排名', 'results' => $res]);
  }

  // GET /api/pairing?food=
  if ($seg === ['pairing']) {
    $raw = q('food', 30);
    $f = fold($raw);
    $hit = null; $len = 0;
    if ($f !== '') {
      foreach ($D['pairing'] as $p) {
        foreach ($p['keys'] as $k) {
          // 單字的別名（炸、炒、辣、麵）只在整句就是這個字時才算，避免「炸醬麵」被當成鹽酥雞
          $kl = mb_strlen($k, 'UTF-8');
          if ($kl === 1 && $f !== $k) continue;
          if ($k !== '' && (strpos($f, $k) !== false || strpos($k, $f) !== false) && $kl > $len) { $hit = $p; $len = $kl; }
        }
      }
    }
    if (!$hit) {
      $g = $D['generic'];
      ok(['food' => $raw, 'matched' => null, 'body' => $g['body'], 'acidity' => $g['acidity'], 'temperature' => $g['temp'], 'principle' => $g['principle'], 'examples' => [], 'results' => []]);
    }
    $ex = [];
    foreach ($hit['examples'] as $id) {
      if (!isset($D['brands'][$id])) continue;
      $b = $D['brands'][$id];
      $ex[] = ['id' => $id, 'name_ja' => $b['ja'], 'name_zh' => $b['zh'], 'url' => url('brand', $id)];
    }
    ok(['food' => $raw, 'matched' => $hit['name'], 'body' => $hit['body'], 'acidity' => $hit['acidity'], 'temperature' => $hit['temp'], 'principle' => $hit['principle'], 'examples' => $ex, 'results' => $ex]);
  }

  // GET /api/breweries/search?q=&limit=10
  if ($seg === ['breweries', 'search']) {
    $raw = q('q', 50);
    $limit = intq('limit', 10, 1, 30);
    $f = fold($raw);
    if ($f === '') ok(['query' => $raw, 'results' => []]);
    $hits = [];
    foreach ($D['brewSearch'] as $row) {
      $s = 0;
      foreach (explode('|', $row[1]) as $n) {
        if ($n === '') continue;
        if ($n === $f) $s = max($s, 100); elseif (strpos($n, $f) === 0) $s = max($s, 80); elseif (strpos($n, $f) !== false) $s = max($s, 60);
      }
      if ($s) $hits[$row[0]] = $s;
    }
    arsort($hits);
    $res = [];
    foreach (array_slice(array_keys($hits), 0, $limit, true) as $id) {
      $id = (int)$id; $w = $D['breweries'][$id]; $p = place($id);
      $bs = [];
      foreach ($D['brewBrands'][$id] ?? [] as $bid) $bs[] = ['id' => $bid, 'name_ja' => $D['brands'][$bid]['ja'], 'name_zh' => $D['brands'][$bid]['zh'], 'rank' => $D['brands'][$bid]['rank'], 'url' => url('brand', $bid)];
      $res[] = ['id' => $id, 'name_ja' => $w['ja'], 'name_zh' => $w['zh'], 'prefecture' => $p['prefecture'], 'brands' => $bs, 'url' => url('brewery', $id)];
    }
    ok(['query' => $raw, 'results' => $res]);
  }

  // GET /api/awards?year=YYYY
  if ($seg === ['awards']) {
    $y = q('year', 4);
    $years = [];
    foreach ($D['awards'] as $a) if ($a['year']) $years[(int)$a['year']] = true;
    krsort($years);
    $res = [];
    foreach ($D['awards'] as $a) {
      if ($y !== '' && (string)$a['year'] !== $y) continue;
      $a['url'] = $a['brand_id'] ? url('brand', (int)$a['brand_id']) : $D['site'] . 'awards/';
      $res[] = $a;
    }
    ok(['year' => $y === '' ? null : $y, 'available_years' => array_keys($years), 'results' => $res]);
  }

  // GET /api/regions/{地區或縣}/brands?limit=20
  if (count($seg) === 3 && $seg[0] === 'regions' && $seg[2] === 'brands') {
    $raw = mb_substr(rawurldecode($seg[1]), 0, 20, 'UTF-8');
    $f = fold($raw);
    $limit = intq('limit', 20, 1, 100);
    $areaIds = []; $label = null;
    foreach ($D['regions'] as $r) { if ($f !== '' && ($r['key'] === $f || strpos($r['key'], $f) !== false)) { $areaIds = $r['areas']; $label = $r['name']; break; } }
    if (!$areaIds) {
      foreach ($D['areas'] as $id => $a) {
        $n1 = fold($a['ja']); $n2 = fold($a['zh']);
        if ($f !== '' && (strpos($n1, $f) === 0 || strpos($n2, $f) === 0 || $f === (string)$id)) { $areaIds = [$id]; $label = $a['zh']; break; }
      }
    }
    if (!$areaIds) {
      $names = [];
      foreach ($D['regions'] as $r) $names[] = $r['name'];
      ok(['region' => $raw, 'available_regions' => $names, 'results' => []]);
    }
    $ids = [];
    foreach ($D['brands'] as $id => $b) {
      $w = $D['breweries'][$b['brewery']] ?? null;
      if ($w && in_array($w['area'], $areaIds, true) && ($b['rank'] !== null || $b['area_rank'] !== null)) $ids[] = $id;
    }
    usort($ids, function ($a, $b) use ($D) {
      $x = $D['brands'][$a]; $y = $D['brands'][$b];
      return [$x['rank'] ?? 9999, $x['area_rank'] ?? 9999, $a] <=> [$y['rank'] ?? 9999, $y['area_rank'] ?? 9999, $b];
    });
    $res = [];
    foreach (array_slice($ids, 0, $limit) as $id) $res[] = brief((int)$id) + ['area_rank' => $D['brands'][$id]['area_rank']];
    ok(['region' => $label, 'sort' => '全國排名優先，其次縣內排名', 'results' => $res]);
  }

  // GET /api/shops/nearby?lat=&lng=&limit=3&brand={銘柄 id}
  // 例：LINE 使用者傳送位置訊息 → 回覆最近的店家。座標只用來計算距離，不記錄、不快取到檔案以外的地方
  if ($seg === ['shops', 'nearby']) {
    $lat = q('lat', 12); $lng = q('lng', 12);
    $limit = intq('limit', 3, 1, 20);
    $brand = intq('brand', 0, 0, 999999999);
    if (!preg_match('/^-?\d{1,2}(\.\d{1,8})?$/', $lat) || !preg_match('/^-?\d{1,3}(\.\d{1,8})?$/', $lng)) ok(['results' => [], 'message' => '請提供 lat、lng（十進位座標）']);
    $la = (float)$lat; $ln = (float)$lng;
    if ($la < -90 || $la > 90 || $ln < -180 || $ln > 180) ok(['results' => []]);
    $K = (float)$D['boostKm'];
    $rows = [];
    foreach ($D['shopsGeo'] as $s) {
      if ($brand && !in_array($brand, $s['brands'], true)) continue;
      $r = M_PI / 180;
      $x = sin(($s['lat'] - $la) * $r / 2) ** 2 + cos($la * $r) * cos($s['lat'] * $r) * sin(($s['lng'] - $ln) * $r / 2) ** 2;
      $d = 12742 * asin(sqrt($x));
      $slot = $brand ? ($s['slots'][$brand] ?? [null, false]) : [null, false]; // 指定銘柄時，也看這支酒自己的贊助版位與順序
      $paid = $s['tier'] !== '免費' || $slot[1];
      $boost = $paid && $d <= $K;
      $rows[] = [$boost ? 0 : 1, $boost ? [$slot[0] ?? PHP_INT_MAX, array_search($s['tier'], ['精選', '推薦', '免費'], true)] : [0, 0], $d, $s, $paid];
    }
    usort($rows, function ($a, $b) { return [$a[0], $a[1], $a[2]] <=> [$b[0], $b[1], $b[2]]; });
    $res = [];
    foreach (array_slice($rows, 0, $limit) as $row) {
      $s = $row[3];
      $bs = [];
      foreach (array_slice($s['brands'], 0, 10) as $bid) $bs[] = ['id' => $bid, 'name_zh' => $D['brands'][$bid]['zh'], 'url' => url('brand', $bid)];
      $res[] = ['name' => $s['name'], 'type' => $s['type'], 'city' => $s['city'], 'address' => $s['address'], 'phone' => $s['phone'],
        'distance_km' => round($row[2], 2), 'tier' => $s['tier'], 'sponsored' => $row[4], 'brands' => $bs,
        'map_url' => 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode($s['lat'] . ',' . $s['lng']),
        'url' => $s['url'] !== '' ? $s['url'] : $D['site'] . 'shops/'];
    }
    ok(['sort' => '附近 ' . $K . ' 公里內的贊助店家優先，其餘依距離', 'results' => $res]);
  }

  out(404, ['error' => ['code' => 'not_found', 'message' => '沒有這個 API，請見 ' . $D['site'] . 'api/openapi.json'], 'results' => []]);
}
