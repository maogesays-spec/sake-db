<?php
// 後台「酒款」三層架構：地區（縣）→ 銘柄 → 酒款；新增酒款先選地區與銘柄；匯入酒款清單（CSV）
// 只能由登入後的 index.php → data.php 載入（CSRF 已在 index.php 檢查）
declare(strict_types=1);
if (!function_exists('post')) { http_response_code(404); exit; }

// 地區順序照前台 /areas/ 的九大地方與縣順序（app.js 的 REGIONS）
const SAKE_TREE_REGIONS = [
  '北海道' => ['北海道'],
  '東北' => ['青森県', '岩手県', '宮城県', '秋田県', '山形県', '福島県'],
  '關東' => ['茨城県', '栃木県', '群馬県', '埼玉県', '千葉県', '東京都', '神奈川県'],
  '北陸・甲信越' => ['新潟県', '富山県', '石川県', '福井県', '山梨県', '長野県'],
  '東海' => ['岐阜県', '静岡県', '愛知県', '三重県'],
  '近畿' => ['滋賀県', '京都府', '大阪府', '兵庫県', '奈良県', '和歌山県'],
  '中國' => ['鳥取県', '島根県', '岡山県', '広島県', '山口県'],
  '四國' => ['徳島県', '香川県', '愛媛県', '高知県'],
  '九州・沖繩' => ['福岡県', '佐賀県', '長崎県', '熊本県', '大分県', '宮崎県', '鹿児島県', '沖縄県'],
];
const SAKE_RECENT_DAYS = 7; // 最近編輯過的銘柄預設展開

// 縣名（日文）→ [地方, 順序]
function sake_area_pos(string $ja): array {
  $i = 0; foreach (SAKE_TREE_REGIONS as $r => $ps) foreach ($ps as $p) { if ($p === $ja) return [$r, $i]; $i++; }
  return ['', 999];
}
// 所有縣，照前台順序
function sake_areas(PDO $db): array {
  $a = $db->query('SELECT id, name, zh FROM areas')->fetchAll();
  usort($a, function ($x, $y) { return sake_area_pos($x['name'])[1] <=> sake_area_pos($y['name'])[1] ?: $x['id'] <=> $y['id']; });
  return $a;
}

function sakes_tree_page(PDO $db, string $tabs): void {
  $q = trim(mb_substr((string)($_GET['q'] ?? ''), 0, 50, 'UTF-8')); $draft = ($_GET['draft'] ?? '') === '1'; $open = (string)($_GET['open'] ?? '');
  $rows = $db->query("SELECT s.id, s.name, s.grade, s.status, s.seen, s.brand_id, s.touched_at, s.edited_at,
      b.zh bz, b.name bn, b.seq bseq, w.id wid, w.zh wz, w.name wn, a.id aid, a.name an, a.zh az
    FROM sakes s LEFT JOIN brands b ON b.id = s.brand_id LEFT JOIN breweries w ON w.id = b.brewery_id LEFT JOIN areas a ON a.id = w.area_id ORDER BY s.id")->fetchAll();
  $lastImport = (string)($db->query("SELECT v FROM settings WHERE k = 'sake_import_at'")->fetchColumn() ?: '');
  // 頂部總覽：全部即時計算
  $orph = function (array $r): bool { return $r['aid'] === null || $r['bseq'] === null; };
  $nAll = count($rows); $nPend = 0; $nOrph = 0; $brandSet = [];
  foreach ($rows as $r) { if ($r['status'] === 'pending') $nPend++; if ($orph($r)) $nOrph++; else $brandSet[(int)$r['brand_id']] = 1; }
  // 篩選與搜尋（酒造、銘柄、酒款名、編號任一層）
  $qn = $q !== '' ? sake_norm($q) : '';
  $hit = function (array $r) use ($qn, $q): bool {
    if ($qn === '') return true;
    foreach ([$r['wz'], $r['wn'], $r['bz'], $r['bn'], $r['name']] as $v) if ($v !== null && mb_strpos(sake_norm((string)$v), $qn) !== false) return true;
    return strpos((string)$r['id'], $q) === 0;
  };
  $show = array_values(array_filter($rows, function ($r) use ($draft, $hit) { return (!$draft || $r['status'] === 'pending') && $hit($r); }));
  $recent = date('Y-m-d H:i:s', time() - SAKE_RECENT_DAYS * 86400);
  // 分組：未歸類永遠置頂；其餘 地區 → 銘柄 → 酒款
  $orphans = []; $tree = [];
  foreach ($show as $r) {
    if ($orph($r)) { $orphans[] = $r; continue; }
    $aid = (int)$r['aid']; $bid = (int)$r['brand_id'];
    $tree[$aid] ??= ['an' => $r['an'], 'az' => $r['az'], 'b' => []];
    $tree[$aid]['b'][$bid] ??= ['wz' => $r['wz'], 'bz' => $r['bz'], 's' => []];
    $tree[$aid]['b'][$bid]['s'][] = $r;
  }
  uksort($tree, function ($x, $y) use ($tree) { return sake_area_pos($tree[$x]['an'])[1] <=> sake_area_pos($tree[$y]['an'])[1] ?: $x <=> $y; });
  $sakeRow = function (array $r) use ($lastImport): string {
    $p = $r['status'] === 'pending';
    return '<a class="tr-sake" href="?p=data&amp;e=sakes&amp;id=' . h(rawurlencode((string)$r['id'])) . '"><i class="dot ' . ($p ? 'pend' : 'live') . '" title="' . ($p ? '草稿' : '已上線') . '"></i><code>' . h((string)$r['id']) . '</code><span class="nm">' . h((string)$r['name']) . '</span>'
      . ($r['grade'] !== '' ? '<small class="g">' . h((string)$r['grade']) . '</small>' : '')
      . ($p && (int)$r['seen'] > 0 ? '<small class="tag">被拍 ' . (int)$r['seen'] . ' 次</small>' : '')
      . ($lastImport !== '' && $r['touched_at'] !== null && (string)$r['touched_at'] >= $lastImport ? '<small class="tag">本次有異動</small>' : '') . '</a>';
  };
  $base = '?p=data&amp;e=sakes' . ($draft ? '&amp;draft=1' : '') . ($q !== '' ? '&amp;q=' . h(rawurlencode($q)) : '');
  $b = $tabs . '<div class="tr-sum"><span>酒款 <b>' . $nAll . '</b></span><span>銘柄 <b>' . count($brandSet) . '</b></span><span' . ($nOrph ? ' class="bad"' : '') . '>未歸類 <b>' . $nOrph . '</b></span><span>草稿待審 <b>' . $nPend . '</b></span></div>'
    . '<p class="tr-links"><a href="?p=data&amp;e=sakes&amp;id=new">＋ 新增酒款</a><a href="/manage/?p=sakeimport">匯入酒款清單（CSV）</a><a href="/manage/?p=musubi">匯入酒結び開放資料</a><a href="/manage/?p=labellog">看拍酒標紀錄</a></p>'
    . '<form class="tr-tools" method="get"><input type="hidden" name="p" value="data"><input type="hidden" name="e" value="sakes">'
    . '<input type="search" name="q" value="' . h($q) . '" placeholder="搜尋酒造、銘柄或酒款名"><label class="ck"><input type="checkbox" name="draft" value="1"' . ($draft ? ' checked' : '') . '> 只看草稿</label><button>套用</button>'
    . '<a href="' . $base . '&amp;open=all">全部展開</a><a href="' . $base . '&amp;open=none">全部收合</a>' . ($q !== '' || $draft ? '<a href="?p=data&amp;e=sakes">清除</a>' : '') . '</form>';
  if ($q !== '') $b .= '<p class="msg">搜尋「' . h($q) . '」：' . count($show) . ' 支' . (count($show) ? '，所屬地區與銘柄已展開。' : '。') . '</p>';
  if ($orphans) {
    $b .= '<details class="tr-area tr-orph" open><summary><b>未歸類</b><span class="muted">對不到銘柄或地區的酒款，請改成正確的所屬銘柄</span><span class="cnt bad">' . count($orphans) . '</span></summary><div class="tr-in">';
    foreach ($orphans as $r) $b .= $sakeRow($r);
    $b .= '</div></details>';
  }
  foreach ($tree as $a) {
    $n = 0; foreach ($a['b'] as $x) $n += count($x['s']);
    $bh = ''; $anyOpen = false;
    uasort($a['b'], function ($x, $y) { return count($y['s']) <=> count($x['s']) ?: strcmp((string)$x['wz'] . '|' . (string)$x['bz'], (string)$y['wz'] . '|' . (string)$y['bz']); }); // 酒款多的銘柄在前
    foreach ($a['b'] as $x) {
      $o = $open === 'all' || ($open !== 'none' && ($q !== '' || array_filter($x['s'], function ($r) use ($recent) { return $r['status'] === 'pending' || ($r['edited_at'] !== null && (string)$r['edited_at'] >= $recent); })));
      $anyOpen = $anyOpen || $o;
      $bh .= '<details class="tr-brand"' . ($o ? ' open' : '') . '><summary><span class="bw">' . h((string)$x['wz']) . '</span><span class="sep">｜</span><b>' . h((string)$x['bz']) . '</b><span class="cnt">' . count($x['s']) . '</span></summary><div class="tr-in">';
      foreach ($x['s'] as $r) $bh .= $sakeRow($r);
      $bh .= '</div></details>';
    }
    $ao = $open !== 'none' || $anyOpen;
    $b .= '<details class="tr-area"' . ($ao ? ' open' : '') . '><summary><b>' . h((string)$a['az']) . '</b><span class="muted">' . h(sake_area_pos((string)$a['an'])[0]) . '</span><span class="cnt">' . $n . '</span></summary><div class="tr-in">' . $bh . '</div></details>';
  }
  if (!$show) $b .= '<p class="muted">' . ($draft ? '沒有草稿。' : '沒有符合的酒款。') . '</p>';
  page('酒款', $b);
}

// 新增酒款：先選地區 → 銘柄，再填酒款（避免產生未歸類的資料）
function sake_new_pick(PDO $db, string $tabs): void {
  $aid = (int)($_GET['area'] ?? 0);
  $b = $tabs . '<p><a href="?p=data&amp;e=sakes">← 回列表</a></p><ol class="tr-steps"><li class="' . ($aid ? 'done' : 'on') . '">選地區</li><li class="' . ($aid ? 'on' : '') . '">選銘柄</li><li>填酒款</li></ol>';
  if (!$aid) {
    $b .= '<div class="card"><h2>1. 這支酒在哪個縣？</h2><div class="tr-pick">';
    $cnt = []; foreach ($db->query('SELECT w.area_id a, COUNT(*) n FROM brands b JOIN breweries w ON w.id = b.brewery_id WHERE b.seq IS NOT NULL GROUP BY w.area_id') as $r) $cnt[(int)$r['a']] = (int)$r['n'];
    $cur = '';
    foreach (sake_areas($db) as $a) {
      $rg = sake_area_pos($a['name'])[0]; if ($rg !== $cur) { $b .= '<h3>' . h($rg ?: '其他') . '</h3>'; $cur = $rg; }
      $b .= '<a href="?p=data&amp;e=sakes&amp;id=new&amp;area=' . (int)$a['id'] . '">' . h($a['zh']) . '<small>' . ($cnt[(int)$a['id']] ?? 0) . ' 個銘柄</small></a>';
    }
    page('酒款：新增', $b . '</div></div>');
  }
  $q = $db->prepare('SELECT zh FROM areas WHERE id = ?'); $q->execute([$aid]); $az = $q->fetchColumn(); if ($az === false) fail('找不到這個縣。', 404);
  $q = $db->prepare('SELECT b.id, b.zh, b.name, w.zh wz, (SELECT COUNT(*) FROM sakes s WHERE s.brand_id = b.id) n FROM brands b JOIN breweries w ON w.id = b.brewery_id WHERE w.area_id = ? AND b.seq IS NOT NULL ORDER BY w.zh, b.zh'); $q->execute([$aid]);
  $b .= '<div class="card"><h2>2. ' . h((string)$az) . '的哪個銘柄？</h2><p><a href="?p=data&amp;e=sakes&amp;id=new">← 換縣</a></p><input type="search" class="tr-filter" placeholder="篩選酒造或銘柄" data-filter=".tr-pick a"><div class="tr-pick list">';
  foreach ($q as $r) $b .= '<a href="?p=data&amp;e=sakes&amp;id=new&amp;brand=' . (int)$r['id'] . '">' . h($r['wz']) . '｜<b>' . h($r['zh']) . '</b>' . ($r['name'] !== $r['zh'] ? '（' . h($r['name']) . '）' : '') . '<small>酒款 ' . (int)$r['n'] . ' 支</small></a>';
  page('酒款：新增', $b . '</div><p class="muted">杉玉錄沒有這個銘柄的話，還不能建酒款（銘柄資料來自 Sakenowa）。</p></div>');
}
// 已選好的銘柄：表單上方顯示「縣 ＞ 酒造｜銘柄」
function sake_brand_head(PDO $db, int $brand): string {
  $q = $db->prepare('SELECT b.zh bz, w.zh wz, a.zh az FROM brands b JOIN breweries w ON w.id = b.brewery_id JOIN areas a ON a.id = w.area_id WHERE b.id = ?'); $q->execute([$brand]); $r = $q->fetch();
  return $r ? '<p class="big"><b>' . h($r['az']) . ' ＞ ' . h($r['wz']) . '｜' . h($r['bz']) . '</b>　<a href="?p=data&amp;e=sakes&amp;id=new">換銘柄</a></p>' : '';
}

// ---- 匯入酒款清單（CSV）----
// 欄位用表頭名稱對應（中文或英文都可以）；價格欄一律不讀（站方原則：不填價格）
const SAKE_CSV_COLS = [
  'source' => ['資料來源', '來源', 'source'], 'source_id' => ['來源編號', 'source_id', 'sourceid'],
  'pref' => ['地區_縣', '縣', '都道府縣', '地區', 'prefecture', 'area'], 'brewery' => ['酒造', '酒造名', 'brewery'], 'brewery_ja' => ['酒造_日文'], 'brand' => ['銘柄', 'brand'], 'brand_ja' => ['銘柄_日文'],
  'name' => ['酒款名', '商品名', '酒款', 'name'], 'name_ja' => ['酒款名_日文'], 'summary' => ['簡易描述', 'summary'],
  'grade' => ['特定名稱', 'grade'], 'polish' => ['精米步合', '精米歩合', 'polish'], 'abv' => ['酒精度', 'アルコール分', 'abv'], 'ml' => ['容量_ml', '容量', 'ml'], 'rice' => ['使用米', '原料米', 'rice'],
  'smv' => ['日本酒度', 'smv'], 'acidity' => ['酸度', 'acidity'], 'yeast' => ['酵母', 'yeast'], 'jan' => ['jan碼', 'jan', 'jan條碼', '條碼'],
];
const SAKE_CSV_MAX_ROWS = 5000;

function sake_csv_rows(string $raw): array {
  if (strncmp($raw, "\xEF\xBB\xBF", 3) === 0) $raw = substr($raw, 3);
  if (!mb_check_encoding($raw, 'UTF-8')) throw new DomainException('檔案不是 UTF-8 編碼，請用 Excel「另存新檔 → CSV UTF-8」再上傳');
  $h = fopen('php://temp', 'r+'); fwrite($h, $raw); rewind($h); $out = [];
  while (($r = fgetcsv($h, 0, ',', '"', '')) !== false) $out[] = $r;
  fclose($h); return $out;
}
function sake_csv_map(array $head): array {
  $m = []; foreach ($head as $i => $t) { $t = mb_strtolower(trim((string)$t), 'UTF-8'); foreach (SAKE_CSV_COLS as $k => $names) if (in_array($t, array_map(function ($v) { return mb_strtolower($v, 'UTF-8'); }, $names), true)) $m[$k] = $i; }
  return $m;
}
function sake_csv_source(string $s): string {
  $s = trim($s); if (in_array(mb_strtolower($s, 'UTF-8'), ['酒結び', '酒結', 'musubi', 'sakemusubi', 'sake-musubi'], true)) return 'musubi';
  return mb_substr($s, 0, 10, 'UTF-8');
}
// 銘柄名＋酒造＋縣 → 銘柄編號；對不到或分不出來回傳原因
function sake_csv_brand(PDO $db, string $brand, string $brew, string $pref): array {
  static $all = null;
  if ($all === null) $all = $db->query('SELECT b.id, b.name, b.zh, w.name wn, w.zh wz, a.name an, a.zh az FROM brands b JOIN breweries w ON w.id = b.brewery_id JOIN areas a ON a.id = w.area_id WHERE b.seq IS NOT NULL')->fetchAll();
  $n = sake_norm($brand); if ($n === '') return [null, '銘柄是空白'];
  $c = array_values(array_filter($all, function ($r) use ($n) { return sake_norm($r['name']) === $n || sake_norm($r['zh']) === $n; }));
  if (!$c) return [null, '杉玉錄沒有「' . $brand . '」這個銘柄'];
  $core = function (string $s): string { return sake_norm((string)preg_replace('/(株式会社|株式會社|（株）|\(株\)|合資会社|合資會社|合名会社|合名會社|有限会社|有限會社)/u', '', $s)); };
  if (count($c) > 1 && $brew !== '') { $bc = $core($brew); $c2 = array_values(array_filter($c, function ($r) use ($bc, $core) { return $bc !== '' && ($core($r['wn']) === $bc || $core($r['wz']) === $bc || mb_strpos($core($r['wn']), $bc) !== false || mb_strpos($bc, $core($r['wn'])) !== false); })); if ($c2) $c = $c2; }
  if (count($c) > 1 && $pref !== '') { $pc = sake_norm((string)preg_replace('/[都道府県縣]$/u', '', $pref)); $c2 = array_values(array_filter($c, function ($r) use ($pc) { return $pc !== '' && (mb_strpos(sake_norm($r['an']), $pc) === 0 || mb_strpos(sake_norm($r['az']), $pc) === 0); })); if ($c2) $c = $c2; }
  if (count($c) > 1) return [null, '同名的「' . $brand . '」有 ' . count($c) . ' 個（' . implode('、', array_map(function ($r) { return $r['wz'] . '・' . $r['az']; }, array_slice($c, 0, 4))) . '），請填酒造或縣'];
  // 有填酒造但對不上：不硬湊（例外：銘柄唯一、而且縣也對得上，多半是酒造改名，例如旭酒造 → 獺祭）
  $prefOk = function (array $r) use ($pref): bool { $pc = sake_norm((string)preg_replace('/[都道府県縣]$/u', '', $pref)); return $pc !== '' && (mb_strpos(sake_norm($r['an']), $pc) === 0 || mb_strpos(sake_norm($r['az']), $pc) === 0); };
  if ($brew !== '' && !$prefOk($c[0])) { $bc = $core($brew); $r = $c[0]; if ($bc !== '' && $core($r['wn']) !== $bc && $core($r['wz']) !== $bc && mb_strpos($core($r['wn']), $bc) === false && mb_strpos($bc, $core($r['wn'])) === false && mb_strpos($core($r['wz']), $bc) === false) return [null, '銘柄「' . $brand . '」在杉玉錄屬於' . $r['wz'] . '，和填的酒造「' . $brew . '」不同']; }
  return [(int)$c[0]['id'], ''];
}
// 整理一列的欄位；回傳 [資料, 錯誤原因]
function sake_csv_fields(array $row, array $map): array {
  $g = function (string $k, int $n = 200) use ($row, $map): string { return isset($map[$k]) ? trim(mb_substr((string)($row[$map[$k]] ?? ''), 0, $n, 'UTF-8')) : ''; };
  $src = sake_csv_source($g('source', 30)); if ($src === '') return [null, '資料來源是空白（必填）'];
  $name = sake_tw($g('name') !== '' ? $g('name') : $g('name_ja')); if ($name === '') return [null, '酒款名是空白'];
  // 容量可以寫多個（180;300;720;1800）：有 720 就用 720，否則用第一個
  $mlList = array_values(array_filter(array_map('trim', preg_split('/[;；、,，\/]+/u', $g('ml', 60)) ?: []), 'strlen'));
  $mlOne = in_array('720', array_map(function ($v) { return (string)preg_replace('/\D/', '', $v); }, $mlList), true) ? '720' : ($mlList[0] ?? '');
  require_once dirname(__DIR__) . '/inc/label.php';
  $sp = label_specs(['polish' => $g('polish', 10), 'abv' => $g('abv', 15), 'ml' => $mlOne]);
  foreach (['polish' => [$g('polish', 15), '精米步合'], 'abv' => [$g('abv', 15), '酒精度'], 'ml' => [$mlOne, '容量']] as $k => [$raw, $t]) if ($raw !== '' && ($sp[$k] === null || $sp[$k] === '')) return [null, $t . '「' . $raw . '」看不懂'];
  $gr = $g('grade', 30); $grade = $gr === '' ? '' : (SAKE_GRADE_JA[str_replace([' ', '　'], '', $gr)] ?? null); if ($grade === null) return [null, '特定名稱「' . $gr . '」看不懂（例：純米大吟醸、本醸造）'];
  $jan = (string)preg_replace('/\D/', '', $g('jan', 20)); if ($jan !== '' && !jan_ok($jan)) return [null, 'JAN「' . $g('jan', 20) . '」檢查碼不對'];
  return [['source' => $src, 'source_id' => $g('source_id', 20), 'pref' => $g('pref', 20), 'brewery' => $g('brewery'), 'brewery_ja' => $g('brewery_ja'), 'brand' => $g('brand') !== '' ? $g('brand') : $g('brand_ja'), 'name' => $name, 'summary' => $g('summary', 300), 'grade' => $grade,
    'polish' => $sp['polish'], 'abv' => $sp['abv'], 'ml' => $sp['ml'], 'rice' => sake_tw($g('rice', 100)), 'smv' => $g('smv', 10), 'acidity' => $g('acidity', 10), 'yeast' => $g('yeast', 100), 'jan' => $jan], ''];
}
// 匯入：新增一律進草稿；已存在（來源編號，或 酒造＋銘柄＋酒款名）就更新並標「本次有異動」
// 已上線的酒款只補空白欄位、不覆蓋（沒有人工覆核不改公開的內容）
function sake_csv_import(PDO $db, string $raw, string $me): array {
  $rows = sake_csv_rows($raw); if (count($rows) < 2) throw new DomainException('檔案裡沒有資料列');
  $map = sake_csv_map($rows[0]);
  foreach (['source' => '資料來源', 'brand' => '銘柄', 'name' => '酒款名'] as $k => $t) if (!isset($map[$k])) throw new DomainException('找不到「' . $t . '」欄（第一列要是欄位名稱）');
  if (count($rows) - 1 > SAKE_CSV_MAX_ROWS) throw new DomainException('一次最多 ' . SAKE_CSV_MAX_ROWS . ' 列');
  $now = date('Y-m-d H:i:s'); $res = ['new' => 0, 'upd' => 0, 'same' => 0, 'fail' => []];
  $fields = ['grade', 'polish', 'abv', 'ml', 'rice', 'smv', 'acidity', 'yeast', 'jan', 'summary'];
  $db->beginTransaction();
  try {
    $seq = (int)$db->query('SELECT COALESCE(MAX(seq), -1) + 1 FROM sakes')->fetchColumn();
    foreach (array_slice($rows, 1) as $i => $row) {
      $line = $i + 2; if (count(array_filter($row, function ($v) { return trim((string)$v) !== ''; })) === 0) continue;
      [$f, $why] = sake_csv_fields($row, $map); if (!$f) { $res['fail'][] = [$line, $why]; continue; }
      [$bid, $why] = sake_csv_brand($db, $f['brand'], $f['brewery'] !== '' ? $f['brewery'] : $f['brewery_ja'], $f['pref']);
      if (!$bid && $f['brewery_ja'] !== '' && $f['brewery_ja'] !== $f['brewery']) { [$bid2] = sake_csv_brand($db, $f['brand'], $f['brewery_ja'], $f['pref']); if ($bid2) $bid = $bid2; } if (!$bid) { $res['fail'][] = [$line, $why]; continue; }
      $old = false;
      if ($f['source_id'] !== '') { $q = $db->prepare('SELECT * FROM sakes WHERE source = ? AND source_id = ?'); $q->execute([$f['source'], $f['source_id']]); $old = $q->fetch(); }
      if (!$old) { $q = $db->prepare('SELECT * FROM sakes WHERE brand_id = ?'); $q->execute([$bid]); foreach ($q as $r) if (sake_norm((string)$r['name']) === sake_norm($f['name'])) { $old = $r; break; } }
      if ($old) {
        $set = []; $vals = [];
        foreach ($fields as $k) { $v = $f[$k]; if ($v === null || $v === '') continue; if ($old['status'] === 'live' && $old[$k] !== null && (string)$old[$k] !== '') continue; if ((string)$old[$k] === (string)$v) continue; $set[] = "`$k` = ?"; $vals[] = $v; }
        if ($old['status'] !== 'live' && $old['name'] !== $f['name']) { $set[] = '`name` = ?'; $vals[] = $f['name']; }
        if ($old['source'] === '' && $old['source_id'] === '') { $set[] = '`source` = ?'; $vals[] = $f['source']; $set[] = '`source_id` = ?'; $vals[] = $f['source_id']; }
        $set[] = '`touched_at` = ?'; $vals[] = $now; $vals[] = $old['id'];
        $db->prepare('UPDATE sakes SET ' . implode(', ', $set) . ' WHERE id = ?')->execute($vals); // 欄位名稱只取自上面的固定清單
        if (count($set) > 1) $res['upd']++; else $res['same']++;
      } else {
        $id = next_sake_id($db, $bid);
        $db->prepare("INSERT INTO sakes (id, seq, brand_id, name, grade, polish, abv, ml, rice, smv, acidity, yeast, jan, summary, notes, status, seen, source, source_id, touched_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,'','pending',0,?,?,?)")
          ->execute([$id, $seq++, $bid, $f['name'], $f['grade'], $f['polish'], $f['abv'], $f['ml'], $f['rice'], $f['smv'], $f['acidity'], $f['yeast'], $f['jan'], $f['summary'], $f['source'], $f['source_id'], $now]);
        $res['new']++;
      }
    }
    $db->prepare("INSERT INTO settings (k, v) VALUES ('sake_import_at', ?) ON DUPLICATE KEY UPDATE v = VALUES(v)")->execute([$now]);
    audit_any($db, $me, '匯入酒款清單', 'sakes:csv', null, ['新增' => $res['new'], '更新' => $res['upd'], '沒有變動' => $res['same'], '失敗' => count($res['fail'])]);
    $db->commit();
  } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
  return $res;
}
// 範例 CSV：表頭＋兩列範例（UTF-8 加 BOM，Excel 直接打開不會亂碼）
const SAKE_CSV_SAMPLE = [ // 欄位照毛毛的匯入檔（2026-12-31 山口縣獺祭修正版）
  ['來源編號', '地區_縣', '酒造', '酒造_日文', '銘柄', '銘柄_日文', '酒款名', '酒款名_日文', '特定名稱', '使用米', '精米步合', '酒精度', '日本酒度', '酸度', '酵母', '容量_ml', 'JAN碼', '資料來源', '來源網址', '蔵元確認', '狀態', '簡易描述', '備註'],
  ['', '山口縣', '旭酒造株式會社', '旭酒造株式会社', '獺祭', '獺祭', '純米大吟醸 45', '純米大吟醸45', '純米大吟醸', '山田錦', '45', '15', '', '', '', '180;300;720;1800', '', '酒造官網', 'https://dassai.com/product/main/45.html', '1', '草稿', '', '範例列：來源編號沒有就留空'],
  ['', '石川縣', '東酒造', '東酒造', '神泉', '神泉', '純米吟醸 Seven', '純米吟醸 Seven', '純米吟醸', '五百万石', '55', '15-16', '+3', '1.4', '金沢酵母', '720', '', '酒造官網', '', '', '草稿', '', ''],
];
function sake_csv_sample(): void {
  header('Content-Type: text/csv; charset=utf-8'); header('Content-Disposition: attachment; filename="sake-import-sample.csv"'); header('Cache-Control: no-store');
  $h = fopen('php://output', 'w'); fwrite($h, "\xEF\xBB\xBF"); foreach (SAKE_CSV_SAMPLE as $r) fputcsv($h, $r, ',', '"', ''); fclose($h); exit;
}
function sake_import_page(PDO $db, string $me, string $csrf, bool $isPost): void {
  sakes_ready($db); $db->exec(SETTINGS_SQL); $out = '';
  if (!$isPost && ($_GET['sample'] ?? '') === '1') sake_csv_sample();
  if ($isPost) {
    $u = $_FILES['csv'] ?? null;
    if (!is_array($u) || ($u['error'] ?? 1) !== UPLOAD_ERR_OK || !is_uploaded_file((string)$u['tmp_name'])) $out = '<p class="msg bad">請選擇 CSV 檔案。</p>';
    elseif ((int)$u['size'] > 3000000) $out = '<p class="msg bad">檔案太大，請小於 3 MB（約 5,000 列）。</p>';
    else {
      try {
        $r = sake_csv_import($db, (string)file_get_contents((string)$u['tmp_name']), $me);
        $out = '<div class="card' . ($r['fail'] ? ' warn' : '') . '"><h2>匯入結果</h2><p class="tr-sum"><span>新增 <b>' . $r['new'] . '</b></span><span>更新 <b>' . $r['upd'] . '</b></span><span>沒有變動 <b>' . $r['same'] . '</b></span><span' . ($r['fail'] ? ' class="bad"' : '') . '>失敗 <b>' . count($r['fail']) . '</b></span></p>'
          . '<p>新增的酒款都是<b>草稿</b>，網站看不到；請到酒款列表勾「只看草稿」逐支覆核後按「准許上架」。更新過的酒款會標「本次有異動」。</p>';
        if ($r['fail']) { $out .= '<h3>失敗的列（沒有匯入）</h3><table><tr><th>列號</th><th>原因</th></tr>'; foreach ($r['fail'] as [$l, $w]) $out .= '<tr><td>' . (int)$l . '</td><td>' . h($w) . '</td></tr>'; $out .= '</table>'; }
        $out .= '<p><a href="?p=data&amp;e=sakes&amp;draft=1">看草稿 →</a></p></div>';
      } catch (DomainException $e) { $out = '<p class="msg bad">沒有匯入：' . h($e->getMessage()) . '。</p>'; }
      catch (Throwable $e) { $out = '<p class="msg bad">沒有匯入：資料庫發生錯誤，整份檔案都沒有寫入。</p>'; }
    }
  }
  $cols = []; foreach (SAKE_CSV_COLS as $k => $n) $cols[] = '<code>' . h($n[0]) . '</code>';
  page('匯入酒款清單', '<p><a href="?p=data&amp;e=sakes">← 回酒款</a></p>' . $out
    . '<form method="post" enctype="multipart/form-data" class="card">' . $csrf . '<label>CSV 檔案（UTF-8，第一列是欄位名稱）<input type="file" name="csv" accept=".csv,text/csv" required></label><button class="ok">匯入</button></form>'
    . '<p><a class="dl" href="/manage/?p=sakeimport&amp;sample=1" download>⬇ 下載範例 CSV</a>　用 Excel 打開、照欄位填好，另存成「CSV UTF-8」再上傳。</p>'
    . '<div class="card"><h2>格式</h2><p>可以用的欄位：' . implode('、', $cols) . '。<b>資料來源、銘柄、酒款名</b>必填；縣、酒造用來分辨同名銘柄，建議都填。容量可以寫多個（例 180;300;720），會存 720，沒有 720 就存第一個。來源網址、蔵元確認、狀態、備註、價格不會匯入（一律先進草稿）。</p>'
    . '<ul><li>同一支酒：有來源編號時用「資料來源＋來源編號」比對，沒有時用「酒造＋銘柄＋酒款名」比對。重複的會更新那一支，不會多一筆。</li>'
    . '<li>新增的一律是草稿，人工覆核才上線；已上線的酒款只補空白欄位，不覆蓋已經有的內容。</li>'
    . '<li>資料來源填「酒結び」時，網站會標示 CC BY 4.0 出處。</li><li>對不到銘柄的列會列出原因，不會硬湊。</li></ul></div>');
}
