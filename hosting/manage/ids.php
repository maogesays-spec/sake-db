<?php
// ---- 銘柄對照：疑似同筆（人工確認）、未對應清單（沒有 Sakenowa 編號）、回填 Sakenowa 編號、手動新增銘柄、紀錄 ----
// 紅線：猜錯編號會把別支酒的評分、排名接過來，所以這頁的每個對應都要人按確認，而且留紀錄
declare(strict_types=1);
require_once dirname(__DIR__) . '/inc/ids.php';

function ids_link(PDO $db, string $kind, int $own, ?int $sn, string $action, string $me, string $note): void {
  $db->prepare('INSERT INTO id_links (kind, own_id, sakenowa_id, action, username, note) VALUES (?,?,?,?,?,?)')->execute([$kind, $own, $sn, $action, $me, mb_substr($note, 0, 300, 'UTF-8')]);
}
function ids_brand(PDO $db, int $id): ?array {
  $q = $db->prepare('SELECT b.*, w.name wn, w.zh wz, w.area_id aid, a.zh az FROM brands b JOIN breweries w ON w.id = b.brewery_id JOIN areas a ON a.id = w.area_id WHERE b.id = ?'); $q->execute([$id]); return $q->fetch() ?: null;
}
function ids_brewery(PDO $db, int $id): ?array { $q = $db->prepare('SELECT w.*, a.zh az FROM breweries w JOIN areas a ON a.id = w.area_id WHERE w.id = ?'); $q->execute([$id]); return $q->fetch() ?: null; }
function ids_brand_line(array $b): string {
  return '<a href="/brand/' . (int)$b['id'] . '/" target="_blank">' . h($b['zh']) . ($b['name'] !== $b['zh'] ? '（' . h($b['name']) . '）' : '') . '</a>　' . h($b['wz']) . '・' . h($b['az']) . '　<span class="muted">編號 ' . (int)$b['id'] . '・' . ($b['sakenowa_id'] !== null ? 'Sakenowa ' . (int)$b['sakenowa_id'] : '無 Sakenowa 編號') . '</span>';
}

// 回填 Sakenowa 編號（規則 7）：只接上編號與評分、排名、風味；杉玉錄自建的名稱、介紹、酒款、照片都不動
// 同步時 Sakenowa 已經另外建了一筆（source = sakenowa）→ 把那筆的評分資料移過來，那筆標「已併入」並隱藏
function ids_fill(PDO $db, string $kind, int $own, int $sn, string $me): string {
  $t = $kind === 'brand' ? 'brands' : 'breweries';
  $q = $db->prepare("SELECT * FROM `$t` WHERE id = ? FOR UPDATE"); $q->execute([$own]); $o = $q->fetch();
  if (!$o || $o['sakenowa_id'] !== null || $o['merged_into'] !== null) return '這筆已經有 Sakenowa 編號或已併入其他筆';
  $q = $db->prepare("SELECT * FROM `$t` WHERE sakenowa_id = ? FOR UPDATE"); $q->execute([$sn]); $s = $q->fetch();
  $note = '';
  if ($s) {
    if ($s['source'] !== 'sakenowa') return 'Sakenowa 編號 ' . $sn . ' 已經對應到杉玉錄編號 ' . (int)$s['id'] . '（' . $s['zh'] . '）';
    $sid = (int)$s['id'];
    // 那筆已經在用（掛了酒款、店家、得獎、專欄、介紹，或底下有銘柄）：不自動併，避免網址和資料消失
    $used = $kind === 'brand'
      ? (int)$db->query("SELECT (SELECT COUNT(*) FROM sakes WHERE brand_id = $sid) + (SELECT COUNT(*) FROM shop_brands WHERE brand_id = $sid) + (SELECT COUNT(*) FROM awards WHERE brand_id = $sid) + (SELECT COUNT(*) FROM guide_brands WHERE brand_id = $sid) + (SELECT COUNT(*) FROM brand_extras WHERE brand_id = $sid)")->fetchColumn()
      : (int)$db->query("SELECT COUNT(*) FROM brands WHERE brewery_id = $sid AND merged_into IS NULL")->fetchColumn();
    if ($used) return 'Sakenowa 編號 ' . $sn . ' 在杉玉錄已經有一筆在使用中（編號 ' . $sid . '「' . $s['zh'] . '」' . ($kind === 'brand' ? '，有酒款、店家、得獎、專欄或介紹' : '，底下有銘柄') . '），不能自動合併；請確認是不是填錯編號';
    if ($kind === 'brand') {
      foreach (['flavor_charts', 'brand_tag_lists', 'brand_flavor_tags'] as $x) { $db->prepare("DELETE FROM `$x` WHERE brand_id = ?")->execute([$own]); $db->prepare("UPDATE `$x` SET brand_id = ? WHERE brand_id = ?")->execute([$own, $sid]); }
      $db->prepare('UPDATE rankings SET brand_id = ? WHERE brand_id = ?')->execute([$own, $sid]);
    }
    $db->prepare("UPDATE `$t` SET sakenowa_id = NULL, source = 'merged', merged_into = ?, seq = NULL WHERE id = ?")->execute([$own, $sid]);
    $note = '同步建立的編號 ' . $sid . ' 已併入';
  }
  $db->prepare("UPDATE `$t` SET sakenowa_id = ? WHERE id = ?")->execute([$sn, $own]);
  ids_link($db, $kind, $own, $sn, 'fill', $me, $note !== '' ? $note : '下次同步會帶入評分');
  return '';
}

// 疑似同筆確認後：把暫停的酒款寫進去
function ids_resolve(PDO $db, string $gkey, string $pick, string $me): string {
  $q = $db->prepare("SELECT * FROM id_pending WHERE gkey = ? AND status = 'pending' ORDER BY id FOR UPDATE"); $q->execute([$gkey]); $rows = $q->fetchAll();
  if (!$rows) return '這組已經處理過了';
  $g = $rows[0]; $cands = array_map('intval', array_filter(explode(',', $g['cands']), 'strlen')); $wc = array_map('intval', array_filter(explode(',', $g['wcands']), 'strlen'));
  if (preg_match('/^b(\d+)$/D', $pick, $m) && in_array((int)$m[1], $cands, true)) {
    $b = ids_brand($db, (int)$m[1]); if (!$b || $b['merged_into'] !== null) return '這個銘柄已經不存在';
    $bid = (int)$b['id'];
    $db->prepare('REPLACE INTO id_alias (area_id, brew_key, brand_key, brand_id, username) VALUES (?,?,?,?,?)')->execute([(int)$g['area_id'], id_key($g['brewery']), id_key($g['brand']), $bid, $me]);
    ids_link($db, 'brand', $bid, $b['sakenowa_id'] !== null ? (int)$b['sakenowa_id'] : null, 'confirm', $me, '確認同一個：' . $g['brewery'] . '／' . $g['brand']);
  } elseif (preg_match('/^w(\d+)$/D', $pick, $m) && ((int)$m[1] === 0 || in_array((int)$m[1], $wc, true))) {
    $w = (int)$m[1];
    if ($w === 0) { if ($g['area_id'] === null) return '要建新酒造，但這批資料沒有縣'; $w = id_new_brewery($db, $g['brewery'], $g['brewery_zh'], (int)$g['area_id'], $g['src'], $me); }
    $bid = id_new_brand($db, $g['brand'], $g['brand_zh'], $w, $g['src'], $me);
    ids_link($db, 'brand', $bid, null, 'confirm', $me, '確認不是同一個，建新銘柄：' . $g['brewery'] . '／' . $g['brand']);
  } else return '請選一個';
  $now = date('Y-m-d H:i:s'); $seq = (int)$db->query('SELECT COALESCE(MAX(seq), -1) + 1 FROM sakes')->fetchColumn(); $n = ['new' => 0, 'upd' => 0, 'same' => 0];
  foreach ($rows as $r) { $f = json_decode($r['row_json'], true, 8, JSON_THROW_ON_ERROR); $n[sake_csv_put($db, $f, $bid, $now, (string)$r['batch'], $seq)]++; }
  $db->prepare("UPDATE id_pending SET status = 'done', done_by = ?, done_at = NOW() WHERE gkey = ? AND status = 'pending'")->execute([$me, $gkey]);
  audit_any($db, $me, '銘柄對照：疑似同筆確認', 'brand:' . $bid, ['酒造' => $g['brewery'], '銘柄' => $g['brand']], ['銘柄編號' => $bid, '新增酒款' => $n['new'], '更新' => $n['upd']]);
  return '';
}

function ids_page(PDO $db, string $me, string $csrf, bool $isPost): void {
  sakes_ready($db); id_tables($db);
  $view = (string)($_POST['view'] ?? $_GET['view'] ?? ''); if (!in_array($view, ['', 'own', 'new', 'log'], true)) $view = '';
  $back = 'p=ids' . ($view !== '' ? '&view=' . $view : '');
  if ($isPost) {
    $do = post('do'); $err = '';
    $db->beginTransaction();
    try {
      if ($do === 'id_resolve') $err = ids_resolve($db, post('g', 64), post('pick', 20), $me);
      elseif ($do === 'id_fill') {
        $kind = post('kind') === 'brewery' ? 'brewery' : 'brand'; $own = (int)post('id', 12);
        $sn = post('sn_pick', 12) !== '' ? post('sn_pick', 12) : trim(post('sn', 12));
        if (!preg_match('/^\d{1,9}$/D', $sn) || (int)$sn < 1) $err = '請填 Sakenowa 編號（數字）或選一個候選';
        elseif (post('sure') !== '1') $err = '請勾選「已經人工確認是同一個」';
        else { $err = ids_fill($db, $kind, $own, (int)$sn, $me); if ($err === '') audit_any($db, $me, '回填 Sakenowa 編號', $kind . ':' . $own, null, ['Sakenowa 編號' => (int)$sn]); }
      } elseif ($do === 'id_create') {
        $name = trim(post('name', 200)); $zh = trim(post('zh', 200)); $src = post('src', 10); if (!isset(ID_SOURCES[$src]) || in_array($src, ['sakenowa', 'merged'], true)) $src = 'admin';
        $w = (int)post('brewery', 12); $wn = trim(post('wname', 200)); $wz = trim(post('wzh', 200)); $area = (int)post('area', 6);
        if ($name === '') $err = '請填銘柄日文名';
        elseif ($w > 0 && !ids_brewery($db, $w)) $err = '酒造編號 ' . $w . ' 不存在';
        elseif ($w <= 0 && ($wn === '' || !$area)) $err = '請填既有的酒造編號，或新酒造的日文名與縣';
        else {
          $bw = $w > 0 ? ids_brewery($db, $w) : null; $pref = $bw ? $bw['az'] : (string)$db->query('SELECT zh FROM areas WHERE id = ' . $area)->fetchColumn();
          $m = id_match($db, $name, $zh, $bw ? $bw['name'] : $wn, $bw ? $bw['zh'] : $wz, $pref);
          if (isset($m['brand'])) $err = '杉玉錄已經有這個銘柄（編號 ' . $m['brand'] . '），不用新增';
          elseif (isset($m['fail'])) $err = $m['fail'];
          elseif (isset($m['hold']) && post('sure') !== '1') $err = '有很像的銘柄或酒造（' . implode('、', array_merge(array_map(function ($x) { return '銘柄 ' . $x; }, $m['hold']), array_map(function ($x) { return '酒造 ' . $x; }, $m['wcands']))) . '），確認不是同一個再勾選「確認不是同一個」';
          else {
            if ($w <= 0) $w = isset($m['new']) && $m['new'] ? $m['new'] : id_new_brewery($db, $wn, $wz, $area, $src, $me);
            $bid = id_new_brand($db, $name, $zh, $w, $src, $me);
            audit_any($db, $me, '新增銘柄（無 Sakenowa 編號）', 'brand:' . $bid, null, ['銘柄' => $name, '酒造編號' => $w, '來源' => ID_SOURCES[$src]]);
            $db->commit(); go('p=ids&view=own', '已新增銘柄「' . ($zh !== '' ? $zh : $name) . '」（編號 ' . $bid . '），網站下次更新後出現。');
          }
        }
      } else $err = '不明的操作';
      if ($err !== '') { $db->rollBack(); go($back, '沒有變更：' . $err . '。'); }
      $db->commit();
    } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); go($back, '沒有變更：資料庫發生錯誤。'); }
    go($back, '已完成。網站下次更新後生效。');
  }
  $np = (int)$db->query("SELECT COUNT(DISTINCT gkey) FROM id_pending WHERE status = 'pending'")->fetchColumn();
  $no = (int)$db->query('SELECT (SELECT COUNT(*) FROM brands WHERE sakenowa_id IS NULL AND merged_into IS NULL) + (SELECT COUNT(*) FROM breweries WHERE sakenowa_id IS NULL AND merged_into IS NULL)')->fetchColumn();
  $tabs = '<p class="tr-links"><a href="?p=data&amp;e=sakes">← 回酒款</a>' . implode('', array_map(function ($v, $t) use ($view) { return '<a href="?p=ids' . ($v !== '' ? '&amp;view=' . $v : '') . '"' . ($v === $view ? ' aria-current="page"' : '') . '>' . $t . '</a>'; }, ['', 'own', 'new', 'log'], ['疑似同筆（' . $np . '）', '未對應清單（' . $no . '）', '＋ 手動新增銘柄', '對照紀錄'])) . '<a href="/manage/?p=brandexport&amp;own=1" download>⬇ 匯出未對應清單（CSV）</a></p>'
    . '<div class="card"><p>杉玉錄的編號才是銘柄、酒造的唯一編號；Sakenowa 編號只是外部對照，可以是空的。<b>不確定就不要對應</b>：猜錯會把別支酒的評分、排名接過來。</p></div>';
  $b = $tabs;
  if ($view === '') {
    $gs = $db->query("SELECT gkey, MIN(created_at) at, COUNT(*) n, MAX(brewery) brewery, MAX(brand) brand, MAX(brand_zh) brand_zh, MAX(brewery_zh) brewery_zh, MAX(area_id) area_id, MAX(cands) cands, MAX(wcands) wcands, GROUP_CONCAT(DISTINCT batch SEPARATOR '、') batches, GROUP_CONCAT(JSON_UNQUOTE(JSON_EXTRACT(row_json, '$.name')) SEPARATOR '、') names FROM id_pending WHERE status = 'pending' GROUP BY gkey ORDER BY at LIMIT 100")->fetchAll();
    if (!$gs) $b .= '<p class="muted">沒有待確認的疑似同筆。</p>';
    foreach ($gs as $g) {
      $az = $g['area_id'] !== null ? (string)$db->query('SELECT zh FROM areas WHERE id = ' . (int)$g['area_id'])->fetchColumn() : '（沒填縣）';
      $o = '';
      foreach (array_filter(explode(',', $g['cands']), 'strlen') as $c) if ($x = ids_brand($db, (int)$c)) $o .= '<label class="ck"><input type="radio" name="pick" value="b' . (int)$c . '" required> 是同一個：' . ids_brand_line($x) . '</label>';
      foreach (array_filter(explode(',', $g['wcands']), 'strlen') as $c) if ($x = ids_brewery($db, (int)$c)) $o .= '<label class="ck"><input type="radio" name="pick" value="w' . (int)$c . '" required> 不是同一個銘柄：建新銘柄，放在既有酒造 <a href="/brewery/' . (int)$c . '/" target="_blank">' . h($x['zh']) . '</a>・' . h($x['az']) . '（編號 ' . (int)$c . '）</label>';
      $o .= '<label class="ck"><input type="radio" name="pick" value="w0" required' . ($g['area_id'] === null ? ' disabled' : '') . '> 都不是：建新銘柄「' . h($g['brand']) . '」和新酒造「' . h($g['brewery']) . '」（' . h($az) . '）</label>';
      $b .= '<form method="post" class="card">' . $csrf . '<input type="hidden" name="do" value="id_resolve"><input type="hidden" name="g" value="' . h($g['gkey']) . '">'
        . '<h3>' . h($g['brewery']) . '／' . h($g['brand']) . ($g['brand_zh'] !== '' && $g['brand_zh'] !== $g['brand'] ? '（' . h($g['brand_zh']) . '）' : '') . '・' . h($az) . '</h3>'
        . '<p class="muted">暫停 ' . (int)$g['n'] . ' 支酒款：' . h(mb_strimwidth((string)$g['names'], 0, 160, '…', 'UTF-8')) . '<br>匯入批次：' . h($g['batches']) . '</p>' . $o
        . '<button class="ok">確認</button><p class="hint">確認後這 ' . (int)$g['n'] . ' 支酒款會以草稿寫進選的銘柄；選「是同一個」會記住這個對照，下次匯入同樣寫法會直接對上。</p></form>';
    }
    page('銘柄對照：疑似同筆', $b);
  }
  if ($view === 'own') {
    foreach (['brand' => '銘柄', 'brewery' => '酒造'] as $kind => $kt) {
      $t = $kind === 'brand' ? 'brands' : 'breweries';
      $rows = $kind === 'brand'
        ? $db->query("SELECT b.*, w.name wn, w.zh wz, a.zh az, (SELECT COUNT(*) FROM sakes s WHERE s.brand_id = b.id) ns FROM brands b JOIN breweries w ON w.id = b.brewery_id JOIN areas a ON a.id = w.area_id WHERE b.sakenowa_id IS NULL AND b.merged_into IS NULL ORDER BY b.id DESC LIMIT 300")->fetchAll()
        : $db->query("SELECT w.*, a.zh az, (SELECT COUNT(*) FROM brands b WHERE b.brewery_id = w.id AND b.merged_into IS NULL) ns FROM breweries w JOIN areas a ON a.id = w.area_id WHERE w.sakenowa_id IS NULL AND w.merged_into IS NULL ORDER BY w.id DESC LIMIT 300")->fetchAll();
      $b .= '<h2>' . $kt . '（沒有 Sakenowa 編號，' . count($rows) . ' 筆）</h2>';
      if (!$rows) { $b .= '<p class="muted">沒有。</p>'; continue; }
      $all = $db->query("SELECT x.id, x.name, x.zh, x.sakenowa_id" . ($kind === 'brand' ? ', w.zh wz, a.zh az FROM brands x JOIN breweries w ON w.id = x.brewery_id JOIN areas a ON a.id = w.area_id' : ', a.zh az FROM breweries x JOIN areas a ON a.id = x.area_id') . " WHERE x.source = 'sakenowa' AND x.sakenowa_id IS NOT NULL")->fetchAll();
      foreach ($rows as $r) {
        // 對照候選（規則 4 的比對鍵）：Sakenowa 裡名稱正規化後相同的
        $k = array_filter([sake_norm($r['name']), sake_norm($r['zh'])], 'strlen');
        $cs = array_values(array_filter($all, function ($x) use ($k) { return in_array(sake_norm($x['name']), $k, true) || in_array(sake_norm($x['zh']), $k, true); }));
        $c = ''; foreach (array_slice($cs, 0, 6) as $x) $c .= '<label class="ck"><input type="radio" name="sn_pick" value="' . (int)$x['sakenowa_id'] . '"> 候選：' . h($x['zh']) . '（' . h($x['name']) . '）' . (isset($x['wz']) ? '　' . h($x['wz']) : '') . '・' . h($x['az']) . '　<span class="muted">Sakenowa ' . (int)$x['sakenowa_id'] . '</span></label>';
        $b .= '<form method="post" class="card">' . $csrf . '<input type="hidden" name="view" value="own"><input type="hidden" name="do" value="id_fill"><input type="hidden" name="kind" value="' . $kind . '"><input type="hidden" name="id" value="' . (int)$r['id'] . '">'
          . '<h3><a href="/' . $kind . '/' . (int)$r['id'] . '/" target="_blank">' . h($r['zh']) . '</a>' . ($r['name'] !== $r['zh'] ? '（' . h($r['name']) . '）' : '') . '</h3>'
          . '<p class="muted">編號 ' . (int)$r['id'] . '・' . ($kind === 'brand' ? h($r['wz']) . '・' : '') . h($r['az']) . '・來源：' . h(ID_SOURCES[$r['source']] ?? $r['source']) . '・' . ($kind === 'brand' ? '酒款 ' : '銘柄 ') . (int)$r['ns'] . '</p>'
          . '<details><summary>回填 Sakenowa 編號</summary>' . ($c !== '' ? $c : '<p class="muted">Sakenowa 目前沒有名稱相近的' . $kt . '。</p>')
          . '<label>或直接填 Sakenowa 編號<input name="sn" inputmode="numeric" pattern="\d{1,9}"></label><label class="ck"><input type="checkbox" name="sure" value="1" required> 已經人工確認是同一個' . $kt . '</label>'
          . '<button class="ok">回填</button><p class="hint">只接上 Sakenowa 編號和評分、排名、風味；杉玉錄自建的名稱、介紹、酒款、照片不會被覆蓋。</p></details></form>';
      }
    }
    page('銘柄對照：未對應清單', $b);
  }
  if ($view === 'new') {
    $areas = ''; foreach ($db->query('SELECT id, zh FROM areas WHERE seq IS NOT NULL ORDER BY seq') as $a) $areas .= '<option value="' . (int)$a['id'] . '">' . h($a['zh']) . '</option>';
    $src = ''; foreach (['admin', 'scan', 'photo', 'musubi'] as $k) $src .= '<option value="' . $k . '">' . h(ID_SOURCES[$k]) . '</option>';
    $b .= '<form method="post" class="card">' . $csrf . '<input type="hidden" name="view" value="new"><input type="hidden" name="do" value="id_create">'
      . '<p>Sakenowa 沒有收錄的銘柄才在這裡新增：會發杉玉錄自己的編號，Sakenowa 編號留空，網站不顯示評分、排名。</p>'
      . '<label>銘柄日文名（必填）<input name="name" required maxlength="200"></label><label>銘柄中文名（網站顯示；空白就用日文名）<input name="zh" maxlength="200"></label>'
      . '<fieldset><legend>酒造</legend><label>既有酒造的編號（酒造頁網址 /brewery/編號/）<input name="brewery" inputmode="numeric"></label><p class="hint">或新酒造：</p>'
      . '<label>新酒造日文名<input name="wname" maxlength="200"></label><label>新酒造中文名<input name="wzh" maxlength="200"></label><label>縣<select name="area"><option value="">選縣</option>' . $areas . '</select></label></fieldset>'
      . '<label>來源<select name="src">' . $src . '</select></label><label class="ck"><input type="checkbox" name="sure" value="1"> 有很像的銘柄時：確認不是同一個</label><button class="ok">新增</button></form>';
    page('銘柄對照：手動新增銘柄', $b);
  }
  $rows = $db->query('SELECT * FROM id_links ORDER BY id DESC LIMIT 200')->fetchAll();
  $act = ['create' => '新建', 'confirm' => '疑似同筆確認', 'fill' => '回填 Sakenowa 編號'];
  $b .= '<table><tr><th>時間</th><th>對象</th><th>動作</th><th>Sakenowa</th><th>確認者</th><th>說明</th></tr>';
  foreach ($rows as $r) $b .= '<tr><td>' . h($r['at']) . '</td><td><a href="/' . h($r['kind']) . '/' . (int)$r['own_id'] . '/" target="_blank">' . ($r['kind'] === 'brand' ? '銘柄 ' : '酒造 ') . (int)$r['own_id'] . '</a></td><td>' . h($act[$r['action']] ?? $r['action']) . '</td><td>' . ($r['sakenowa_id'] !== null ? (int)$r['sakenowa_id'] : '—') . '</td><td>' . h($r['username']) . '</td><td>' . h($r['note']) . '</td></tr>';
  page('銘柄對照：紀錄', $b . '</table>' . ($rows ? '' : '<p class="muted">還沒有紀錄。</p>'));
}
