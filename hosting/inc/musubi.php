<?php
// 酒結び（Sake-Musubi）石川縣開放資料（CC BY 4.0）匯入酒款
// - 只匯能對回杉玉錄既有銘柄的酒款（酒造名＋銘柄名比對），對不上的列出來，不硬湊
// - 同一支用酒結び編號（source_id）辨認：重複匯入只會加新的，不會變兩筆、不會蓋掉後台改過的內容
// - 網站不顯示「蔵元確認」，數值也不宣稱是酒造官方數據（對方的請求事項）
declare(strict_types=1);
require_once __DIR__ . '/db.php';

const MUSUBI_URL = 'https://find-sake.me/open-data/sake_ishikawa.json';
const MUSUBI_PAGE = 'https://www.find-sake.me/open-data/';
const MUSUBI_MAX_BYTES = 10 * 1024 * 1024;
const MUSUBI_GRADE = ['junmai_daiginjo' => '純米大吟釀', 'daiginjo' => '大吟釀', 'junmai_ginjo' => '純米吟釀', 'ginjo' => '吟釀', 'tokubetsu_junmai' => '特別純米', 'junmai' => '純米', 'tokubetsu_honjozo' => '特別本釀造', 'honjozo' => '本釀造', 'futsushu' => '普通酒'];
const MUSUBI_TASTE = ['sweet_dry', 'acidity', 'umami', 'aroma', 'body', 'finish', 'drinkability'];

function musubi_url(): string { $c = app_config(); return (string)($c['musubi_url'] ?? MUSUBI_URL); }

// 下載最新版（官方建議一天最多抓一次即可）
function musubi_fetch(): string {
  if (!function_exists('curl_init')) throw new DomainException('主機沒有開啟 curl，請改用上傳檔案');
  $ch = curl_init(musubi_url()); $buf = '';
  curl_setopt_array($ch, [CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 40, CURLOPT_USERAGENT => 'sakego-import/1.0',
    CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP, CURLOPT_WRITEFUNCTION => function ($c, $d) use (&$buf) { $buf .= $d; return strlen($buf) > MUSUBI_MAX_BYTES ? 0 : strlen($d); }]);
  $ok = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
  if ($ok === false || $code !== 200) throw new DomainException('下載失敗（' . ($code ?: '連不上') . '），可以改用上傳檔案');
  return $buf;
}

function musubi_parse(string $json): array {
  $d = json_decode($json, true);
  if (!is_array($d) || ($d['dataset'] ?? '') !== 'ishikawa-sake-data-sakemusubi' || !is_array($d['records'] ?? null)) throw new DomainException('這不是酒結び石川縣開放資料的 JSON 檔');
  if (($d['license'] ?? '') !== 'CC-BY-4.0') throw new DomainException('授權不是 CC BY 4.0，先不要匯入，請確認對方的授權是否變更');
  return $d;
}

function musubi_n(string $s): string {
  $s = mb_convert_kana($s, 'asKV', 'UTF-8');
  return (string)preg_replace('/(株式会社|有限会社|合名会社|合資会社|\(株\)|（株）|\s)/u', '', $s);
}
function musubi_core(string $s): string { return str_replace(['酒造店', '酒造場', '酒造', '醸造', '本店', '商店'], '', musubi_n($s)); }

// 比對：回傳 ['rows' => 可匯入（含對到的銘柄）, 'miss' => 對不上的, 'version' => 資料版本]
function musubi_plan(PDO $db, array $d): array {
  $br = $db->query("SELECT w.id, w.name FROM breweries w JOIN areas a ON a.id = w.area_id WHERE a.name = '石川県'")->fetchAll();
  $bn = []; foreach ($db->query('SELECT b.id, b.name, b.zh, b.brewery_id FROM brands b WHERE b.seq IS NOT NULL') as $b) $bn[(int)$b['brewery_id']][] = $b;
  $map = []; $rows = []; $miss = [];
  foreach ($d['records'] as $r) {
    if (!is_array($r) || !isset($r['public_id'], $r['name'], $r['brewery']['name'])) continue;
    $bk = (string)($r['brewery']['id'] ?? $r['brewery']['name']);
    if (!array_key_exists($bk, $map)) {
      $x = musubi_n((string)$r['brewery']['name']); $c = musubi_core($x);
      $hit = array_values(array_filter($br, function ($w) use ($x) { return musubi_n($w['name']) === $x; }));
      if (!$hit && $c !== '') $hit = array_values(array_filter($br, function ($w) use ($x, $c) { $wc = musubi_core($w['name']); return $wc !== '' && ($wc === $c || mb_strpos($x, $wc) !== false || mb_strpos(musubi_n($w['name']), $c) !== false); }));
      // Sakenowa 有同名重複的酒造：取有銘柄的那一個
      if (count($hit) > 1 && count(array_unique(array_map(function ($w) { return musubi_n($w['name']); }, $hit))) === 1) { $wb = array_values(array_filter($hit, function ($w) use ($bn) { return !empty($bn[(int)$w['id']]); })); $hit = $wb ? [$wb[0]] : [$hit[0]]; }
      $map[$bk] = count($hit) === 1 ? (int)$hit[0]['id'] : null;
    }
    $wid = $map[$bk]; $nm = musubi_n((string)$r['name']); $brand = null; $prefix = false;
    if ($wid !== null) {
      $cs = $bn[$wid] ?? []; usort($cs, function ($a, $b) { return mb_strlen($b['name']) <=> mb_strlen($a['name']); });
      foreach ($cs as $b) { $k = musubi_n($b['name']); if ($k !== '' && mb_strpos($nm, $k) === 0) { $brand = $b; $prefix = true; break; } }
      if (!$brand) foreach ($cs as $b) { $k = musubi_n($b['name']); if (mb_strlen($k) >= 2 && mb_strpos($nm, $k) !== false) { $brand = $b; break; } }
    }
    if (!$brand) { $miss[] = ['id' => (int)$r['public_id'], 'name' => (string)$r['name'], 'brewery' => (string)$r['brewery']['name'], 'why' => $wid === null ? '酒造對不上' : '杉玉錄沒有這個銘柄']; continue; }
    $rows[] = musubi_row($r, $brand, $prefix);
  }
  return ['rows' => $rows, 'miss' => $miss, 'version' => (string)($d['version'] ?? '')];
}

// 去掉開頭的銘柄名（比對時忽略空白與全半形）
function musubi_strip(string $name, string $brand): string {
  $c = preg_split('//u', mb_convert_kana($name, 'asKV', 'UTF-8'), -1, PREG_SPLIT_NO_EMPTY); $k = preg_split('//u', musubi_n($brand), -1, PREG_SPLIT_NO_EMPTY); $i = 0;
  foreach ($k as $ch) { while ($i < count($c) && preg_match('/\s/u', $c[$i])) $i++; if ($i >= count($c) || $c[$i] !== $ch) return trim($name); $i++; }
  return trim((string)preg_replace('/^[\s・]+/u', '', implode('', array_slice($c, $i))));
}
function musubi_num($v): ?float { return is_int($v) || is_float($v) ? (float)$v : null; }
function musubi_fmt(float $v): string { return rtrim(rtrim(number_format($v, 1, '.', ''), '0'), '.'); }

function musubi_row(array $r, array $brand, bool $prefix): array {
  $name = trim((string)$r['name']);
  if ($prefix) $name = musubi_strip($name, $brand['name']);
  $grade = MUSUBI_GRADE[$r['category'] ?? ''] ?? '';
  if ($name === '') $name = $grade !== '' ? $grade : '（無品名）';
  $rg = is_array($r['ranges'] ?? null) ? $r['ranges'] : [];
  $abv = ''; $a = $rg['abv_pct'] ?? null;
  if (is_array($a) && count($a) === 2 && musubi_num($a[0]) !== null && musubi_num($a[1]) !== null) $abv = musubi_fmt((float)$a[0]) . '-' . musubi_fmt((float)$a[1]);
  elseif (($v = musubi_num($r['abv_pct'] ?? null)) !== null) $abv = musubi_fmt($v);
  if (!preg_match('/^\d{1,2}(\.\d)?(-\d{1,2}(\.\d)?)?$/', $abv)) $abv = '';
  $pol = musubi_num($r['polishing_ratio_pct'] ?? null); $pol = $pol !== null && $pol > 0 && $pol <= 100 ? (int)round($pol) : null;
  $vol = array_values(array_filter((array)($r['volumes_ml'] ?? []), function ($v) { return is_int($v) && $v >= 50 && $v <= 20000; }));
  $ml = $vol ? (in_array(720, $vol, true) ? 720 : min($vol)) : null;
  $smv = ($v = musubi_num($r['sake_meter_value'] ?? null)) !== null ? ($v > 0 ? '+' : '') . musubi_fmt($v) : '';
  $acid = ($v = musubi_num($r['titratable_acidity'] ?? null)) !== null ? musubi_fmt($v) : '';
  $t = []; foreach (MUSUBI_TASTE as $k) { $v = $r['taste'][$k] ?? null; if (is_int($v) && $v >= 1 && $v <= 5) $t[$k] = $v; }
  $cut = function ($v, int $n): string { return mb_substr(trim((string)$v), 0, $n, 'UTF-8'); };
  return ['source_id' => (string)(int)$r['public_id'], 'brand_id' => (int)$brand['id'], 'brand' => (string)$brand['zh'], 'name' => $cut(sake_tw($name), 200), 'grade' => $grade,
    'polish' => $pol, 'abv' => $abv, 'ml' => $ml, 'rice' => $cut(sake_tw((string)($r['rice'] ?? '')), 100), 'smv' => $smv, 'acidity' => $acid, 'yeast' => $cut(sake_tw((string)($r['yeast'] ?? '')), 100),
    'taste' => $t ? json_encode($t) : '', 'orig' => (string)$r['name']];
}

// 已經匯過的酒結び編號（不論上架或待覆核）
function musubi_have(PDO $db): array { sakes_ready($db); $h = []; foreach ($db->query("SELECT source_id FROM sakes WHERE source = 'musubi'") as $r) $h[$r['source_id']] = true; return $h; }

function musubi_import(PDO $db, array $plan): int {
  sakes_ready($db); $have = musubi_have($db); $n = 0;
  $seq = (int)$db->query('SELECT COALESCE(MAX(seq), -1) + 1 FROM sakes')->fetchColumn();
  $q = $db->prepare("INSERT INTO sakes (id, seq, brand_id, name, grade, polish, abv, ml, rice, smv, acidity, yeast, taste, notes, source, source_id, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, '', 'musubi', ?, 'live')");
  foreach ($plan['rows'] as $r) {
    if (isset($have[$r['source_id']])) continue;
    $q->execute([next_sake_id($db, $r['brand_id']), $seq++, $r['brand_id'], $r['name'], $r['grade'], $r['polish'], $r['abv'], $r['ml'], $r['rice'], $r['smv'], $r['acidity'], $r['yeast'], $r['taste'], $r['source_id']]);
    $have[$r['source_id']] = true; $n++;
  }
  return $n;
}
