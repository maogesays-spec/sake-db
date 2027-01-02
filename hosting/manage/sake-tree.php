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

// 篩選條件（GET）：搜尋、縣、銘柄、狀態、匯入批次；draft=1 是舊網址（＝只看草稿）
function sake_filter(): array {
  $g = function (string $k, int $n = 100): string { return is_string($_GET[$k] ?? null) ? trim(mb_substr($_GET[$k], 0, $n, 'UTF-8')) : ''; };
  $st = $g('st', 10); if (!in_array($st, ['pending', 'live'], true)) $st = ($_GET['draft'] ?? '') === '1' ? 'pending' : '';
  return ['q' => $g('q', 50), 'st' => $st, 'area' => max(0, (int)$g('area', 9)), 'brand' => max(0, (int)$g('brand', 9)), 'batch' => $g('batch', 100)];
}
function sake_filter_qs(array $f): string {
  $o = ['p' => 'data', 'e' => 'sakes']; foreach (['q', 'st', 'batch'] as $k) if ($f[$k] !== '') $o[$k] = $f[$k]; foreach (['area', 'brand'] as $k) if ($f[$k]) $o[$k] = $f[$k];
  return http_build_query($o);
}
// 篩選與搜尋（酒造、銘柄、酒款名、編號任一層）：列表和匯出共用
function sake_filter_hit(array $f): callable {
  $q = $f['q']; $qn = $q !== '' ? sake_norm($q) : '';
  return function (array $r) use ($qn, $q, $f): bool {
    if ($f['st'] !== '' && $r['status'] !== $f['st']) return false;
    if ($f['area'] && (int)$r['aid'] !== $f['area']) return false;
    if ($f['brand'] && (int)$r['brand_id'] !== $f['brand']) return false;
    if ($f['batch'] !== '' && $r['batch'] !== $f['batch']) return false;
    if ($qn === '') return true;
    foreach ([$r['wz'], $r['wn'], $r['bz'], $r['bn'], $r['name']] as $v) if ($v !== null && mb_strpos(sake_norm((string)$v), $qn) !== false) return true;
    return strpos((string)$r['id'], $q) === 0;
  };
}
// 給紀錄看的篩選條件文字
function sake_filter_text(PDO $db, array $f): string {
  $t = [];
  if ($f['area']) { $q = $db->prepare('SELECT zh FROM areas WHERE id = ?'); $q->execute([$f['area']]); $t[] = '縣：' . ($q->fetchColumn() ?: $f['area']); }
  if ($f['brand']) { $q = $db->prepare('SELECT zh FROM brands WHERE id = ?'); $q->execute([$f['brand']]); $t[] = '銘柄：' . ($q->fetchColumn() ?: $f['brand']); }
  if ($f['st']) $t[] = '狀態：' . ($f['st'] === 'pending' ? '草稿' : '已上線');
  if ($f['batch'] !== '') $t[] = '匯入批次：' . $f['batch'];
  if ($f['q'] !== '') $t[] = '搜尋：' . $f['q'];
  return $t ? implode('、', $t) : '沒有篩選';
}

function sakes_tree_page(PDO $db, string $tabs, string $csrf = ''): void {
  sake_ops_ready($db);
  $f = sake_filter(); $q = $f['q']; $draft = $f['st'] === 'pending'; $open = (string)($_GET['open'] ?? '');
  $rows = $db->query("SELECT s.id, s.name, s.grade, s.status, s.seen, s.brand_id, s.touched_at, s.edited_at, s.batch,
      b.zh bz, b.name bn, b.seq bseq, w.id wid, w.zh wz, w.name wn, a.id aid, a.name an, a.zh az
    FROM sakes s LEFT JOIN brands b ON b.id = s.brand_id LEFT JOIN breweries w ON w.id = b.brewery_id LEFT JOIN areas a ON a.id = w.area_id ORDER BY s.id")->fetchAll();
  $lastImport = (string)($db->query("SELECT v FROM settings WHERE k = 'sake_import_at'")->fetchColumn() ?: '');
  // 頂部總覽：全部即時計算
  $orph = function (array $r): bool { return $r['aid'] === null || $r['bseq'] === null; };
  $nAll = count($rows); $nPend = 0; $nOrph = 0; $brandSet = []; $areaOpt = []; $brandOpt = []; $batchOpt = [];
  foreach ($rows as $r) {
    if ($r['status'] === 'pending') $nPend++;
    if ($orph($r)) { $nOrph++; } else { $brandSet[(int)$r['brand_id']] = 1; $areaOpt[(int)$r['aid']] = [$r['az'], $r['an']]; if (!$f['area'] || (int)$r['aid'] === $f['area']) $brandOpt[(int)$r['brand_id']] = $r['wz'] . '｜' . $r['bz']; }
    if ($r['batch'] !== '') $batchOpt[$r['batch']] = ($batchOpt[$r['batch']] ?? 0) + 1;
  }
  // 篩選與搜尋（酒造、銘柄、酒款名、編號任一層）
  $hit = sake_filter_hit($f);
  $show = array_values(array_filter($rows, $hit));
  $filtered = $f['area'] || $f['brand'] || $f['batch'] !== '' || $q !== '';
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
    return '<div class="tr-sake"><input type="checkbox" class="bk-s" data-id="' . h((string)$r['id']) . '" aria-label="選取 ' . h((string)$r['id']) . '"><a class="tr-link" href="?p=data&amp;e=sakes&amp;id=' . h(rawurlencode((string)$r['id'])) . '"><i class="dot ' . ($p ? 'pend' : 'live') . '" title="' . ($p ? '草稿' : '已上線') . '"></i><code>' . h((string)$r['id']) . '</code><span class="nm">' . h((string)$r['name']) . '</span>'
      . ($r['grade'] !== '' ? '<small class="g">' . h((string)$r['grade']) . '</small>' : '')
      . ($p && (int)$r['seen'] > 0 ? '<small class="tag">被拍 ' . (int)$r['seen'] . ' 次</small>' : '')
      . ($lastImport !== '' && $r['touched_at'] !== null && (string)$r['touched_at'] >= $lastImport ? '<small class="tag">本次有異動</small>' : '') . '</a></div>';
  };
  $base = '?' . h(sake_filter_qs($f));
  $opt = function (array $list, $cur): string { $o = ''; foreach ($list as $v => $t) $o .= '<option value="' . h((string)$v) . '"' . ((string)$v === (string)$cur ? ' selected' : '') . '>' . h($t) . '</option>'; return $o; };
  uasort($areaOpt, function ($x, $y) { return sake_area_pos($x[1])[1] <=> sake_area_pos($y[1])[1]; });
  asort($brandOpt); krsort($batchOpt);
  $b = $tabs . '<div class="tr-sum"><span>酒款 <b>' . $nAll . '</b></span><span>銘柄 <b>' . count($brandSet) . '</b></span><span' . ($nOrph ? ' class="bad"' : '') . '>未歸類 <b>' . $nOrph . '</b></span><span>草稿待審 <b>' . $nPend . '</b></span></div>'
    . '<p class="tr-links"><a href="?p=data&amp;e=sakes&amp;id=new">＋ 新增酒款</a><a href="/manage/?p=sakeimport">匯入酒款清單（CSV）</a><a href="/manage/?p=musubi">匯入酒結び開放資料</a><a href="/manage/?p=labellog">看拍酒標紀錄</a><a href="/manage/?p=sakeops">批次紀錄</a><a href="/manage/?p=photos">照片投稿</a><a href="/manage/?p=ids">銘柄對照</a><a href="/manage/?' . h(str_replace('p=data&e=sakes', 'p=sakeexport', sake_filter_qs($f))) . '" download>⬇ 匯出酒款（CSV' . ($filtered || $f['st'] !== '' ? '，目前篩選的 ' . count($show) . ' 支' : '') . '）</a><a href="/manage/?p=brandexport" download>⬇ 匯出銘柄（CSV）</a></p>'
    . '<form class="tr-tools" method="get"><input type="hidden" name="p" value="data"><input type="hidden" name="e" value="sakes">'
    . '<input type="search" name="q" value="' . h($q) . '" placeholder="搜尋酒造、銘柄或酒款名">'
    . '<select name="area" aria-label="縣"><option value="">全部縣</option>' . $opt(array_map(function ($x) { return $x[0]; }, $areaOpt), $f['area'] ?: '') . '</select>'
    . '<select name="brand" aria-label="銘柄"><option value="">全部銘柄</option>' . $opt($brandOpt, $f['brand'] ?: '') . '</select>'
    . '<select name="st" aria-label="狀態"><option value="">全部狀態</option>' . $opt(['pending' => '只看草稿', 'live' => '只看已上線'], $f['st']) . '</select>'
    . '<select name="batch" aria-label="匯入批次"><option value="">全部匯入批次</option>' . $opt(array_combine(array_map('strval', array_keys($batchOpt)), array_map(function ($k, $n) { return $k . '（' . $n . ' 支）'; }, array_map('strval', array_keys($batchOpt)), $batchOpt)) ?: [], $f['batch']) . '</select>'
    . '<button>套用</button><a href="' . $base . '&amp;open=all">全部展開</a><a href="' . $base . '&amp;open=none">全部收合</a>' . ($filtered || $f['st'] ? '<a href="?p=data&amp;e=sakes">清除</a>' : '') . '</form>';
  if ($filtered || $f['st']) $b .= '<p class="msg">' . h(sake_filter_text($db, $f)) . '：' . count($show) . ' 支' . ($filtered && count($show) ? '，所屬地區與銘柄已展開。' : '。') . '</p>';
  // 批次工具列：有勾選時出現（固定在列表上方）；選取的編號送出時由 admin.js 填進 ids
  $b .= '<form method="post" id="bulk" class="bulk">' . $csrf . '<input type="hidden" name="ids" value=""><input type="hidden" name="cond" value="' . h(sake_filter_text($db, $f)) . '"><input type="hidden" name="back" value="' . h(sake_filter_qs($f)) . '">'
    . '<div class="bulk-sel"><label class="ck"><input type="checkbox" id="bk-all"> 全選目前展開的</label><button type="button" class="link" id="bk-match" hidden data-f="' . ($filtered || $f['st'] ? '1' : '') . '">選取全部符合篩選的 ' . count($show) . ' 支</button></div>'
    . '<div class="bulk-bar" hidden><span>已選 <b id="bk-n">0</b> 支</span><button type="button" class="link" id="bk-clear">清除選取</button>'
    . '<button name="do" value="bulk_check" class="ok">批次上架</button><button name="do" value="bulk_unpublish" data-act="下架">批次下架</button><button name="do" value="bulk_delete" class="no" data-act="刪除（只刪草稿）">批次刪除</button></div></form>';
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
      $o = $open === 'all' || ($open !== 'none' && ($filtered || array_filter($x['s'], function ($r) use ($recent) { return $r['status'] === 'pending' || ($r['edited_at'] !== null && (string)$r['edited_at'] >= $recent); })));
      $anyOpen = $anyOpen || $o;
      $bh .= '<details class="tr-brand"' . ($o ? ' open' : '') . '><summary><input type="checkbox" class="bk-b" aria-label="選取這個銘柄的全部酒款"><span class="bw">' . h((string)$x['wz']) . '</span><span class="sep">｜</span><b>' . h((string)$x['bz']) . '</b><span class="cnt">' . count($x['s']) . '</span></summary><div class="tr-in">';
      foreach ($x['s'] as $r) $bh .= $sakeRow($r);
      $bh .= '</div></details>';
    }
    $ao = $open !== 'none' || $anyOpen;
    $b .= '<details class="tr-area"' . ($ao ? ' open' : '') . '><summary><b>' . h((string)$a['az']) . '</b><span class="muted">' . h(sake_area_pos((string)$a['an'])[0]) . '</span><span class="cnt">' . $n . '</span></summary><div class="tr-in">' . $bh . '</div></details>';
  }
  if (!$show) $b .= '<p class="muted">' . ($draft ? '沒有草稿。' : '沒有符合的酒款。') . '</p>';
  page('酒款', $b);
}

// ---- 批次上架、下架、刪除、還原 ----
const SAKE_OPS_SQL = "CREATE TABLE IF NOT EXISTS sake_ops (id INT NOT NULL AUTO_INCREMENT PRIMARY KEY, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, username VARCHAR(100) NOT NULL, action VARCHAR(20) NOT NULL, n INT NOT NULL, cond VARCHAR(300) NOT NULL DEFAULT '', ids MEDIUMTEXT NOT NULL, skipped MEDIUMTEXT NOT NULL, reverted_at DATETIME NULL, reverted_by VARCHAR(100) NULL, KEY (created_at)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
const SAKE_OP_NAMES = ['publish' => '批次上架', 'unpublish' => '批次下架', 'delete' => '批次刪除', 'revert' => '整批還原為草稿'];
const SAKE_BULK_MAX = 5000;
function sake_ops_ready(PDO $db): void { static $d = false; if ($d) return; sakes_ready($db); $db->exec(SAKE_OPS_SQL); $d = true; }
function sake_bulk_ids(string $raw): array {
  $ids = []; foreach (preg_split('/[,\s]+/', $raw, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $v) if (preg_match('/^\d{6}-\d{3}$/', $v)) $ids[$v] = true;
  return array_slice(array_keys($ids), 0, SAKE_BULK_MAX);
}
// 選到的酒款（含所屬銘柄、酒造）；不存在的編號不會出現
function sake_bulk_rows(PDO $db, array $ids): array {
  if (!$ids) return [];
  $q = $db->prepare('SELECT s.*, b.zh bz, b.seq bseq, w.zh wz FROM sakes s LEFT JOIN brands b ON b.id = s.brand_id LEFT JOIN breweries w ON w.id = b.brewery_id WHERE FIND_IN_SET(s.id, ?) ORDER BY s.id');
  $q->execute([implode(',', $ids)]); return $q->fetchAll();
}
// 上架前檢查：酒造、銘柄、酒款名三者齊全才可上架
function sake_publish_problems(array $r): array {
  $w = [];
  if ($r['bz'] === null || $r['bseq'] === null) $w[] = '缺銘柄（所屬銘柄不存在或已停用）';
  elseif ($r['wz'] === null) $w[] = '缺酒造';
  if (trim((string)$r['name']) === '') $w[] = '缺酒款名';
  return $w;
}
function sake_op_log(PDO $db, string $me, string $action, array $ids, string $cond, array $skipped): int {
  $j = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
  $db->prepare('INSERT INTO sake_ops (username, action, n, cond, ids, skipped) VALUES (?,?,?,?,?,?)')->execute([$me, $action, count($ids), mb_substr($cond, 0, 300, 'UTF-8'), json_encode(array_values($ids), $j), json_encode($skipped, $j)]);
  $id = (int)$db->lastInsertId();
  audit_any($db, $me, SAKE_OP_NAMES[$action], 'sakes:bulk#' . $id, null, ['支數' => count($ids), '條件' => $cond, '略過' => count($skipped)]);
  return $id;
}
function sake_bulk_post(PDO $db, string $me, string $csrf, string $do): void {
  sake_ops_ready($db);
  $ids = sake_bulk_ids(post('ids', 100000)); $cond = post('cond', 300);
  $back = post('back', 400); if (!preg_match('/^p=data&e=sakes(&[A-Za-z0-9_%=&.+\-]*)?$/', $back)) $back = 'p=data&e=sakes';
  if (!$ids) go($back, '請先勾選酒款。');
  $rows = sake_bulk_rows($db, $ids);
  $line = function (array $r): string { return $r['id'] . ' ' . $r['name']; };
  if ($do === 'bulk_check') { // 先檢查、列報告，確認後才上架
    $ok = []; $bad = []; $live = [];
    foreach ($rows as $r) { if ($r['status'] !== 'pending') { $live[] = $r; continue; } $w = sake_publish_problems($r); if ($w) $bad[] = [$r, $w]; else $ok[] = $r; }
    $miss = array_diff($ids, array_column($rows, 'id'));
    $t = '<p><a href="?' . h($back) . '">← 回列表</a></p><div class="card wide"><h2>上架前檢查</h2><p class="tr-sum"><span>可上架 <b>' . count($ok) . '</b></span><span' . ($bad ? ' class="bad"' : '') . '>被擋下 <b>' . count($bad) . '</b></span>' . ($live ? '<span>已經上線（略過）<b>' . count($live) . '</b></span>' : '') . ($miss ? '<span>找不到（略過）<b>' . count($miss) . '</b></span>' : '') . '</p>'
      . '<p class="muted">條件：' . h($cond) . '</p>';
    if ($bad) { $t .= '<h3>被擋下的酒款（維持草稿）</h3><table><tr><th>酒款</th><th>原因</th></tr>'; foreach ($bad as [$r, $w]) $t .= '<tr><td><a href="?p=data&amp;e=sakes&amp;id=' . h(rawurlencode($r['id'])) . '">' . h($line($r)) . '</a></td><td>' . h(implode('、', $w)) . '</td></tr>'; $t .= '</table>'; }
    if ($ok) {
      $t .= '<details><summary>可上架的 ' . count($ok) . ' 支</summary><ul class="bk-list">'; foreach ($ok as $r) $t .= '<li>' . h($line($r)) . '（' . h((string)$r['wz']) . '｜' . h((string)$r['bz']) . '）</li>'; $t .= '</ul></details>'
        . '<form method="post">' . $csrf . '<input type="hidden" name="ids" value="' . h(implode(',', array_column($ok, 'id'))) . '"><input type="hidden" name="cond" value="' . h($cond) . '"><input type="hidden" name="back" value="' . h($back) . '">'
        . '<button name="do" value="bulk_publish" class="ok" data-confirm="確定上架 ' . count($ok) . ' 支酒款？">確定上架 ' . count($ok) . ' 支</button></form>';
    } else $t .= '<p class="msg bad">沒有可以上架的酒款。</p>';
    page('批次上架：檢查結果', $t . '</div>');
  }
  if ($do === 'bulk_publish') {
    $done = []; $skip = [];
    foreach ($rows as $r) { if ($r['status'] !== 'pending') continue; $w = sake_publish_problems($r); if ($w) { $skip[] = $line($r) . '：' . implode('、', $w); continue; } $done[] = $r['id']; }
    if (!$done) go($back, '沒有上架：選到的酒款都不能上架。');
    $db->beginTransaction();
    try { $db->prepare("UPDATE sakes SET status = 'live' WHERE status = 'pending' AND FIND_IN_SET(id, ?)")->execute([implode(',', $done)]); $op = sake_op_log($db, $me, 'publish', $done, $cond, $skip); $db->commit(); }
    catch (Throwable $e) { $db->rollBack(); go($back, '沒有上架：資料庫發生錯誤，一支都沒有改。'); }
    go($back, '已上架 ' . count($done) . ' 支' . ($skip ? '（' . count($skip) . ' 支被擋下，維持草稿）' : '') . '，網站' . site_eta() . '自動更新。上錯了可以到「批次紀錄」整批還原（紀錄 #' . $op . '）。');
  }
  if ($do === 'bulk_unpublish') {
    $done = []; foreach ($rows as $r) if ($r['status'] === 'live') $done[] = $r['id'];
    if (!$done) go($back, '沒有下架：選到的酒款都不是已上線。');
    $db->beginTransaction();
    try { $db->prepare("UPDATE sakes SET status = 'pending' WHERE status = 'live' AND FIND_IN_SET(id, ?)")->execute([implode(',', $done)]); sake_op_log($db, $me, 'unpublish', $done, $cond, []); $db->commit(); }
    catch (Throwable $e) { $db->rollBack(); go($back, '沒有下架：資料庫發生錯誤，一支都沒有改。'); }
    go($back, '已下架 ' . count($done) . ' 支（改回草稿），網站' . site_eta() . '自動更新。');
  }
  if ($do === 'bulk_delete') { // 只刪草稿；已上線的跳過並回報
    $done = []; $skip = []; $j = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
    foreach ($rows as $r) { if ($r['status'] === 'pending') $done[] = $r; else $skip[] = $line($r) . '：已上線，不能批次刪除'; }
    if (!$done) go($back, '沒有刪除：已上線的酒款不能批次刪除，已略過 ' . count($skip) . ' 支（' . implode('、', array_map(function ($x) { return explode('：', $x)[0]; }, array_slice($skip, 0, 10))) . (count($skip) > 10 ? '…' : '') . '）。');
    $db->beginTransaction();
    try {
      foreach ($done as $r) { $db->prepare("DELETE FROM sakes WHERE id = ? AND status = 'pending'")->execute([$r['id']]); $old = $r; unset($old['bz'], $old['bseq'], $old['wz']); audit_any($db, $me, '批次刪除酒款', 'sakes:' . $r['id'], $old, null); }
      sake_op_log($db, $me, 'delete', array_column($done, 'id'), $cond, $skip); $db->commit();
    } catch (Throwable $e) { $db->rollBack(); go($back, '沒有刪除：資料庫發生錯誤，一支都沒有刪。'); }
    go($back, '已刪除 ' . count($done) . ' 支草稿，原內容保留在操作紀錄。' . ($skip ? '已上線的 ' . count($skip) . ' 支不能批次刪除，已略過：' . implode('、', array_map(function ($x) { return explode('：', $x)[0]; }, array_slice($skip, 0, 10))) . (count($skip) > 10 ? '…' : '') . '。' : ''));
  }
  go($back, '沒有這個動作。');
}
// 批次紀錄：查每次批次動作；批次上架可以整批還原為草稿
function sake_ops_page(PDO $db, string $me, string $csrf, bool $isPost): void {
  sake_ops_ready($db);
  if ($isPost && post('do') === 'bulk_revert') {
    $q = $db->prepare("SELECT * FROM sake_ops WHERE id = ? AND action = 'publish'"); $q->execute([(int)post('op', 12)]); $op = $q->fetch();
    if (!$op) go('p=sakeops', '找不到這筆批次上架紀錄。');
    if ($op['reverted_at'] !== null) go('p=sakeops', '這批已經還原過了。');
    $ids = array_values(array_filter((array)json_decode((string)$op['ids'], true), 'is_string'));
    $db->beginTransaction();
    try {
      $cur = []; foreach (sake_bulk_rows($db, $ids) as $r) if ($r['status'] === 'live') $cur[] = $r['id'];
      if ($cur) $db->prepare("UPDATE sakes SET status = 'pending' WHERE status = 'live' AND FIND_IN_SET(id, ?)")->execute([implode(',', $cur)]);
      $db->prepare('UPDATE sake_ops SET reverted_at = NOW(), reverted_by = ? WHERE id = ?')->execute([$me, (int)$op['id']]);
      sake_op_log($db, $me, 'revert', $cur, '還原紀錄 #' . $op['id'], array_values(array_diff($ids, $cur)));
      $db->commit();
    } catch (Throwable $e) { $db->rollBack(); go('p=sakeops', '沒有還原：資料庫發生錯誤。'); }
    go('p=sakeops', '已把紀錄 #' . $op['id'] . ' 的 ' . count($cur) . ' 支退回草稿' . (count($ids) > count($cur) ? '（' . (count($ids) - count($cur)) . ' 支已經不是上線狀態或已刪除，略過）' : '') . '，網站' . site_eta() . '自動更新。');
  }
  $t = '<p><a href="?p=data&amp;e=sakes">← 回酒款</a></p><table><tr><th>#</th><th>時間</th><th>帳號</th><th>動作</th><th>支數</th><th>條件</th><th>略過</th><th></th></tr>';
  $n = 0;
  foreach ($db->query('SELECT * FROM sake_ops ORDER BY id DESC LIMIT 200') as $r) {
    $n++; $sk = (array)json_decode((string)$r['skipped'], true); $ids = (array)json_decode((string)$r['ids'], true);
    $t .= '<tr><td>' . (int)$r['id'] . '</td><td class="nw">' . h((string)$r['created_at']) . '</td><td>' . h((string)$r['username']) . '</td><td class="nw">' . h(SAKE_OP_NAMES[$r['action']] ?? $r['action']) . '</td><td>' . (int)$r['n'] . '</td><td>' . h((string)$r['cond'])
      . ($ids ? '<details><summary>酒款編號</summary><p class="s">' . h(implode('、', array_map('strval', $ids))) . '</p></details>' : '') . '</td><td>'
      . ($sk ? '<details><summary>' . count($sk) . ' 支</summary><p class="s">' . h(implode("\n", array_map('strval', $sk))) . '</p></details>' : '0') . '</td><td>';
    if ($r['action'] === 'publish') $t .= $r['reverted_at'] !== null ? '<span class="muted">已還原（' . h((string)$r['reverted_at']) . '）</span>'
      : '<form method="post">' . $csrf . '<input type="hidden" name="op" value="' . (int)$r['id'] . '"><button name="do" value="bulk_revert" data-confirm="確定把這批 ' . (int)$r['n'] . ' 支酒款整批還原為草稿？">整批還原為草稿</button></form>';
    $t .= '</td></tr>';
  }
  page('批次紀錄', $t . '</table>' . ($n ? '' : '<p class="muted">還沒有批次動作。</p>'));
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
  return [['source' => $src, 'source_id' => $g('source_id', 20), 'pref' => $g('pref', 20), 'brewery' => $g('brewery'), 'brewery_ja' => $g('brewery_ja'), 'brand' => $g('brand') !== '' ? $g('brand') : $g('brand_ja'), 'brand_ja' => $g('brand_ja'), 'name' => $name, 'name_ja' => $g('name_ja', 200), 'summary' => $g('summary', 300), 'grade' => $grade,
    'polish' => $sp['polish'], 'abv' => $sp['abv'], 'ml' => $sp['ml'], 'rice' => sake_tw($g('rice', 100)), 'smv' => $g('smv', 10), 'acidity' => $g('acidity', 10), 'yeast' => $g('yeast', 100), 'jan' => $jan], ''];
}
// 一列酒款寫進某個銘柄：已存在（來源編號，或 同銘柄＋酒款名）就更新，否則新增草稿；回傳 new／upd／same
function sake_csv_put(PDO $db, array $f, int $bid, string $now, string $batch, int &$seq): string {
  $fields = ['grade', 'polish', 'abv', 'ml', 'rice', 'smv', 'acidity', 'yeast', 'jan', 'summary', 'name_ja'];
  $old = false;
  if ($f['source_id'] !== '') { $q = $db->prepare('SELECT * FROM sakes WHERE source = ? AND source_id = ?'); $q->execute([$f['source'], $f['source_id']]); $old = $q->fetch(); }
  if (!$old) { $q = $db->prepare('SELECT * FROM sakes WHERE brand_id = ?'); $q->execute([$bid]); foreach ($q as $r) if (sake_norm((string)$r['name']) === sake_norm($f['name'])) { $old = $r; break; } }
  if ($old) {
    $set = []; $vals = [];
    foreach ($fields as $k) { $v = $f[$k] ?? null; if ($v === null || $v === '') continue; if ($old['status'] === 'live' && $old[$k] !== null && (string)$old[$k] !== '') continue; if ((string)$old[$k] === (string)$v) continue; $set[] = "`$k` = ?"; $vals[] = $v; }
    if ($old['status'] !== 'live' && $old['name'] !== $f['name']) { $set[] = '`name` = ?'; $vals[] = $f['name']; }
    if ($old['source'] === '' && $old['source_id'] === '') { $set[] = '`source` = ?'; $vals[] = $f['source']; $set[] = '`source_id` = ?'; $vals[] = $f['source_id']; }
    if ($batch !== '' && (string)($old['batch'] ?? '') === '') { $set[] = '`batch` = ?'; $vals[] = $batch; } // 還沒有批次的補上這次的檔名
    $set[] = '`touched_at` = ?'; $vals[] = $now; $vals[] = $old['id'];
    $db->prepare('UPDATE sakes SET ' . implode(', ', $set) . ' WHERE id = ?')->execute($vals); // 欄位名稱只取自上面的固定清單
    return count($set) > 1 ? 'upd' : 'same';
  }
  $id = next_sake_id($db, $bid);
  $db->prepare("INSERT INTO sakes (id, seq, brand_id, name, name_ja, grade, polish, abv, ml, rice, smv, acidity, yeast, jan, summary, notes, status, seen, source, source_id, touched_at, batch) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,'','pending',0,?,?,?,?)")
    ->execute([$id, $seq++, $bid, $f['name'], $f['name_ja'], $f['grade'], $f['polish'], $f['abv'], $f['ml'], $f['rice'], $f['smv'], $f['acidity'], $f['yeast'], $f['jan'], $f['summary'], $f['source'], $f['source_id'], $now, $batch]);
  return 'new';
}
// 建檔來源（規則 5）：酒結び的檔案記 musubi，其他 CSV 記 scan（小豆掃描）
function sake_csv_origin(array $f): string { return $f['source'] === 'musubi' ? 'musubi' : 'scan'; }
// 匯入：新增一律進草稿；已存在（來源編號，或 酒造＋銘柄＋酒款名）就更新並標「本次有異動」
// 銘柄照編號規則比對：完全比對才寫入；疑似同筆暫停（後台「銘柄對照」人工確認）；都對不到就建新銘柄（Sakenowa 編號留空）
// 已上線的酒款只補空白欄位、不覆蓋（沒有人工覆核不改公開的內容）
function sake_csv_import(PDO $db, string $raw, string $me, string $batch = ''): array {
  require_once dirname(__DIR__) . '/inc/ids.php'; id_tables($db);
  $rows = sake_csv_rows($raw); if (count($rows) < 2) throw new DomainException('檔案裡沒有資料列');
  $map = sake_csv_map($rows[0]);
  foreach (['source' => '資料來源', 'brand' => '銘柄', 'name' => '酒款名'] as $k => $t) if (!isset($map[$k])) throw new DomainException('找不到「' . $t . '」欄（第一列要是欄位名稱）');
  if (count($rows) - 1 > SAKE_CSV_MAX_ROWS) throw new DomainException('一次最多 ' . SAKE_CSV_MAX_ROWS . ' 列');
  $now = date('Y-m-d H:i:s'); $res = ['new' => 0, 'upd' => 0, 'same' => 0, 'hold' => 0, 'brands' => [], 'fail' => []];
  $db->beginTransaction();
  try {
    id_all($db, true);
    $seq = (int)$db->query('SELECT COALESCE(MAX(seq), -1) + 1 FROM sakes')->fetchColumn();
    foreach (array_slice($rows, 1) as $i => $row) {
      $line = $i + 2; if (count(array_filter($row, function ($v) { return trim((string)$v) !== ''; })) === 0) continue;
      [$f, $why] = sake_csv_fields($row, $map); if (!$f) { $res['fail'][] = [$line, $why]; continue; }
      $bid = null;
      // 之前匯入過（同來源＋來源編號）：沿用那支酒款的銘柄
      if ($f['source_id'] !== '') { $q = $db->prepare('SELECT brand_id FROM sakes WHERE source = ? AND source_id = ?'); $q->execute([$f['source'], $f['source_id']]); $bid = $q->fetchColumn() ?: null; }
      if (!$bid) {
        $bj = $f['brand_ja'] !== '' ? $f['brand_ja'] : $f['brand']; $wj = $f['brewery_ja'] !== '' ? $f['brewery_ja'] : $f['brewery'];
        $m = id_match($db, $bj, $f['brand'], $wj, $f['brewery'], $f['pref']);
        if (isset($m['fail'])) { $res['fail'][] = [$line, $m['fail']]; continue; }
        if (isset($m['hold'])) {
          $area = id_area($db, $f['pref']); $rj = json_encode($f, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
          $q = $db->prepare("SELECT 1 FROM id_pending WHERE status = 'pending' AND gkey = ? AND row_json = ?"); $q->execute([id_group_key($area, $wj, $bj), $rj]); if ($q->fetchColumn()) { $res['hold']++; continue; } // 同一份再匯一次不重複暫停
          $db->prepare('INSERT INTO id_pending (src, batch, line, gkey, area_id, brewery, brand, brand_zh, brewery_zh, cands, wcands, row_json) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([sake_csv_origin($f), $batch, $line, id_group_key($area, $wj, $bj), $area, $wj, $bj, $f['brand'], $f['brewery'], implode(',', $m['hold']), implode(',', $m['wcands']), $rj]);
          $res['hold']++; continue;
        }
        if (isset($m['new'])) {
          $w = $m['new'] ?: id_new_brewery($db, $wj, $f['brewery'], (int)id_area($db, $f['pref']), sake_csv_origin($f), $me);
          $bid = id_new_brand($db, $bj, $f['brand'], $w, sake_csv_origin($f), $me); $res['brands'][] = [$bid, $f['brand'] !== '' ? $f['brand'] : $bj];
        } else $bid = $m['brand'];
      }
      $res[sake_csv_put($db, $f, (int)$bid, $now, $batch, $seq)]++;
    }
    $db->prepare("INSERT INTO settings (k, v) VALUES ('sake_import_at', ?) ON DUPLICATE KEY UPDATE v = VALUES(v)")->execute([$now]);
    audit_any($db, $me, '匯入酒款清單', 'sakes:csv', null, ['新增' => $res['new'], '更新' => $res['upd'], '沒有變動' => $res['same'], '疑似同筆暫停' => $res['hold'], '新建銘柄' => count($res['brands']), '失敗' => count($res['fail'])]);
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
// ---- 匯出（CSV，UTF-8 加 BOM，Excel 直接打開）----
// 酒款的欄位名稱和匯入相同：匯出、用 Excel 改、再匯入就會更新同一支（編號、狀態等多的欄位匯入時不讀）
function sake_csv_cell($v): string { $v = (string)$v; return preg_match('/^[=@\t\r]|^[+\-](?![\d.])/u', $v) ? "'" . $v : $v; } // 避免 Excel 把內容當公式執行
function sake_csv_send(string $name, array $head, iterable $rows): void {
  header('Content-Type: text/csv; charset=utf-8'); header('Content-Disposition: attachment; filename="' . $name . '"; filename*=UTF-8\'\'' . rawurlencode($name)); header('Cache-Control: no-store'); header('X-Content-Type-Options: nosniff');
  $h = fopen('php://output', 'w'); fwrite($h, "\xEF\xBB\xBF"); fputcsv($h, $head, ',', '"', '');
  foreach ($rows as $r) fputcsv($h, array_map('sake_csv_cell', $r), ',', '"', ''); fclose($h); exit;
}
function sake_export(PDO $db, string $me): void {
  sakes_ready($db); $f = sake_filter(); $hit = sake_filter_hit($f);
  $rows = array_values(array_filter($db->query("SELECT s.*, b.zh bz, b.name bn, w.zh wz, w.name wn, a.id aid, a.zh az FROM sakes s LEFT JOIN brands b ON b.id = s.brand_id LEFT JOIN breweries w ON w.id = b.brewery_id LEFT JOIN areas a ON a.id = w.area_id ORDER BY s.id")->fetchAll(), $hit));
  audit_any($db, $me, '匯出酒款（CSV）', 'sakes:export', null, ['支數' => count($rows), '篩選' => sake_filter_text($db, $f)]);
  $out = function () use ($rows) { foreach ($rows as $r) yield [$r['id'], $r['status'] === 'pending' ? '草稿' : '已上線', $r['source_id'], (string)$r['az'], (string)$r['wz'], (string)$r['wn'], (string)$r['bz'], (string)$r['bn'], $r['brand_id'], $r['name'], $r['name_ja'] ?? '',
    $r['grade'], $r['rice'], $r['polish'] ?? '', $r['abv'], $r['smv'], $r['acidity'], $r['yeast'], $r['ml'] ?? '', $r['jan'], $r['source'] === 'musubi' ? '酒結び' : ($r['source'] !== '' ? $r['source'] : '杉玉錄'), $r['summary'], $r['comment'], $r['image'], $r['batch'] ?? '', $r['notes']]; };
  sake_csv_send('sakego-sakes-' . date('Ymd-His') . '.csv', ['編號', '狀態', '來源編號', '地區_縣', '酒造', '酒造_日文', '銘柄', '銘柄_日文', '銘柄編號', '酒款名', '酒款名_日文', '特定名稱', '使用米', '精米步合', '酒精度', '日本酒度', '酸度', '酵母', '容量_ml', 'JAN碼', '資料來源', '簡易描述', '毛哥評論', '圖片', '匯入批次', '備註'], $out());
}
// 銘柄：網站上有的全部銘柄（含自建的），附 Sakenowa 編號、來源、酒款數與最新排名
function brand_export(PDO $db, string $me): void {
  sakes_ready($db); ids_ready($db);
  $own = ($_GET['own'] ?? '') === '1';
  $ym = (string)($db->query('SELECT MAX(ym) FROM ranking_areas')->fetchColumn() ?: '');
  $q = $db->prepare("SELECT b.id, b.sakenowa_id, b.source, b.name, b.zh, w.id wid, w.sakenowa_id wsn, w.name wn, w.zh wz, a.zh az,
      (SELECT COUNT(*) FROM sakes s WHERE s.brand_id = b.id AND s.status = 'live') nl, (SELECT COUNT(*) FROM sakes s WHERE s.brand_id = b.id AND s.status = 'pending') np,
      (SELECT MIN(r.rank_no) FROM rankings r WHERE r.brand_id = b.id AND r.ym = ? AND r.area_id = -1) rk, (SELECT MIN(r.rank_no) FROM rankings r WHERE r.brand_id = b.id AND r.ym = ? AND r.area_id <> -1) rka,
      (SELECT COUNT(*) FROM brand_extras e WHERE e.brand_id = b.id AND e.description <> '') ex
    FROM brands b JOIN breweries w ON w.id = b.brewery_id JOIN areas a ON a.id = w.area_id WHERE b.seq IS NOT NULL AND b.merged_into IS NULL" . ($own ? ' AND b.sakenowa_id IS NULL' : '') . ' ORDER BY a.seq, w.seq, b.seq');
  $q->execute([$ym, $ym]); $rows = $q->fetchAll();
  audit_any($db, $me, '匯出銘柄（CSV）', 'brands:export', null, ['筆數' => count($rows), '範圍' => $own ? '未對應 Sakenowa' : '全部']);
  $out = function () use ($rows) { foreach ($rows as $r) yield [$r['id'], $r['sakenowa_id'] ?? '', ID_SOURCES[$r['source']] ?? $r['source'], $r['zh'], $r['name'], $r['wid'], $r['wsn'] ?? '', $r['wz'], $r['wn'], $r['az'], $r['nl'], $r['np'], $r['rk'] ?? '', $r['rka'] ?? '', $r['ex'] ? '有' : '', 'https://www.sakego.com.tw/brand/' . $r['id'] . '/']; };
  sake_csv_send('sakego-brands-' . ($own ? 'unmapped-' : '') . date('Ymd-His') . '.csv', ['銘柄編號', 'Sakenowa編號', '來源', '銘柄', '銘柄_日文', '酒造編號', '酒造Sakenowa編號', '酒造', '酒造_日文', '地區_縣', '已上線酒款', '草稿酒款', '全國排名（' . $ym . '）', '縣內排名', '有介紹', '網址'], $out());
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
        $batch = trim(mb_substr((string)preg_replace('#[\x00-\x1F\x7F<>"\\\\/]#u', '', basename((string)($u['name'] ?? ''))), 0, 100, 'UTF-8')); if ($batch === '') $batch = '匯入 ' . date('Y-m-d H:i');
        $r = sake_csv_import($db, (string)file_get_contents((string)$u['tmp_name']), $me, $batch);
        $out = '<div class="card' . ($r['fail'] ? ' warn' : '') . '"><h2>匯入結果</h2><p class="tr-sum"><span>新增 <b>' . $r['new'] . '</b></span><span>更新 <b>' . $r['upd'] . '</b></span><span>沒有變動 <b>' . $r['same'] . '</b></span><span' . ($r['hold'] ? ' class="bad"' : '') . '>疑似同筆暫停 <b>' . $r['hold'] . '</b></span><span>新建銘柄 <b>' . count($r['brands']) . '</b></span><span' . ($r['fail'] ? ' class="bad"' : '') . '>失敗 <b>' . count($r['fail']) . '</b></span></p>'
          . '<p>新增的酒款都是<b>草稿</b>，網站看不到。這批的匯入批次名稱是「' . h($batch) . '」：到酒款列表用「匯入批次」篩出這批，抽查後全選、按「批次上架」。更新過的酒款會標「本次有異動」。</p>';
        if ($r['hold']) $out .= '<p class="msg bad">有 ' . $r['hold'] . ' 列的銘柄和杉玉錄現有的<b>很像但不完全相同</b>，先暫停沒有匯入，不會自動合併。請到 <a href="?p=ids">銘柄對照 → 疑似同筆</a> 確認是不是同一個，確認後這些酒款會自動補進去。</p>';
        if ($r['brands']) { $out .= '<h3>新建的銘柄（杉玉錄沒有、Sakenowa 編號留空）</h3><ul>'; foreach ($r['brands'] as [$bid, $bn]) $out .= '<li><a href="/brand/' . (int)$bid . '/" target="_blank">' . h($bn) . '</a>（編號 ' . (int)$bid . '）</li>'; $out .= '</ul><p class="hint">都列在 <a href="?p=ids">銘柄對照 → 未對應清單</a>，日後 Sakenowa 收錄時可以回填。</p>'; }
        if ($r['fail']) { $out .= '<h3>失敗的列（沒有匯入）</h3><table><tr><th>列號</th><th>原因</th></tr>'; foreach ($r['fail'] as [$l, $w]) $out .= '<tr><td>' . (int)$l . '</td><td>' . h($w) . '</td></tr>'; $out .= '</table>'; }
        $out .= '<p><a href="?' . h(http_build_query(['p' => 'data', 'e' => 'sakes', 'batch' => $batch])) . '">看這批匯入的酒款 →</a></p></div>';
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
    . '<li>資料來源填「酒結び」時，網站會標示 CC BY 4.0 出處。</li><li>銘柄比對：酒造日文名＋銘柄日文名（同縣）<b>完全相同</b>才直接寫入；只是很像（全半形、空白、新舊字體不同，或同名但酒造不同）的會暫停，到「銘柄對照」人工確認；完全對不到的會建新銘柄（和新酒造），Sakenowa 編號留空，不會硬湊。</li></ul></div>');
}
