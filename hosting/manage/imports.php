<?php
// ---- 酒款匯入防呆（2027-01-02 下午規格）：兩段式匯入、匯入待處理專區、批次紀錄、全庫重複檢查 ----
// 原則：同一支酒不管匯入幾次都只有一筆；重複的一律跳過、不覆蓋既有資料；拿不準的一律進「匯入待處理」等人工判斷
// 比對鍵（由強到弱）：來源＋來源編號 → JAN → 酒造＋銘柄＋酒款名＋容量（正規化後）；正規化只用來比對，顯示名稱永遠照杉玉錄既有登錄
declare(strict_types=1);
require_once dirname(__DIR__) . '/inc/ids.php';

const IMP_BATCH_SQL = "CREATE TABLE IF NOT EXISTS import_batches (id INT NOT NULL AUTO_INCREMENT PRIMARY KEY, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, username VARCHAR(100) NOT NULL, file VARCHAR(200) NOT NULL, status VARCHAR(10) NOT NULL DEFAULT 'preview', raw MEDIUMTEXT NOT NULL, n_rows INT NOT NULL DEFAULT 0, n_new INT NOT NULL DEFAULT 0, n_dup INT NOT NULL DEFAULT 0, n_sus INT NOT NULL DEFAULT 0, n_pend INT NOT NULL DEFAULT 0, n_written INT NOT NULL DEFAULT 0, report MEDIUMTEXT NOT NULL, done_at DATETIME NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
const IMP_PEND_SQL = "CREATE TABLE IF NOT EXISTS import_pending (id INT NOT NULL AUTO_INCREMENT PRIMARY KEY, batch_id INT NOT NULL, file VARCHAR(200) NOT NULL DEFAULT '', line INT NOT NULL DEFAULT 0, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, reason VARCHAR(10) NOT NULL, detail VARCHAR(300) NOT NULL DEFAULT '', raw_json TEXT NOT NULL, bid INT NULL, cands VARCHAR(500) NOT NULL DEFAULT '', wcands VARCHAR(500) NOT NULL DEFAULT '', status VARCHAR(10) NOT NULL DEFAULT 'pending', action VARCHAR(10) NOT NULL DEFAULT '', target VARCHAR(40) NOT NULL DEFAULT '', note VARCHAR(300) NOT NULL DEFAULT '', before_json TEXT NULL, after_json TEXT NULL, done_by VARCHAR(100) NOT NULL DEFAULT '', done_at DATETIME NULL, KEY (status, reason), KEY (batch_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
const DUP_IGNORE_SQL = "CREATE TABLE IF NOT EXISTS dup_ignore (sig CHAR(64) NOT NULL PRIMARY KEY, kind VARCHAR(10) NOT NULL, ids VARCHAR(300) NOT NULL, username VARCHAR(100) NOT NULL, at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
const IMP_REASONS = ['dup' => '疑似重複', 'name' => '名稱疑似同筆', 'nobrew' => '缺對應酒造', 'nobrand' => '缺對應銘柄', 'bad' => '欄位缺失或格式錯誤'];
const IMP_ACTIONS = ['attach' => '改掛既有', 'create' => '確認新增', 'edit' => '編輯後新增', 'skip' => '略過'];
const IMP_RAW_KEYS = ['source', 'source_id', 'pref', 'brewery', 'brewery_ja', 'brand', 'brand_ja', 'name', 'name_ja', 'summary', 'grade', 'polish', 'abv', 'ml', 'rice', 'smv', 'acidity', 'yeast', 'jan'];
const IMP_RAW_LABEL = ['source' => '資料來源', 'source_id' => '來源編號', 'pref' => '地區_縣', 'brewery' => '酒造', 'brewery_ja' => '酒造_日文', 'brand' => '銘柄', 'brand_ja' => '銘柄_日文', 'name' => '酒款名', 'name_ja' => '酒款名_日文', 'summary' => '簡易描述', 'grade' => '特定名稱', 'polish' => '精米步合', 'abv' => '酒精度', 'ml' => '容量_ml', 'rice' => '使用米', 'smv' => '日本酒度', 'acidity' => '酸度', 'yeast' => '酵母', 'jan' => 'JAN碼'];

function imp_ready(PDO $db): void {
  static $done = false; if ($done) return;
  sakes_ready($db); id_tables($db); $db->exec(IMP_BATCH_SQL);
  foreach (['ix_sakes_brand' => 'brand_id', 'ix_sakes_jan' => 'jan', 'ix_sakes_src' => 'source_id'] as $k => $c) if (!$db->query("SHOW INDEX FROM sakes WHERE Key_name = '$k'")->fetchAll()) $db->exec("ALTER TABLE sakes ADD KEY $k ($c)"); // 比對用索引
  $db->exec(IMP_PEND_SQL); $db->exec(DUP_IGNORE_SQL);
  // 上午版「疑似同筆」暫停的列搬進匯入待處理（只搬一次）
  foreach ($db->query("SELECT * FROM id_pending WHERE status = 'pending'")->fetchAll() as $r) {
    $f = json_decode((string)$r['row_json'], true) ?: []; $raw = array_fill_keys(IMP_RAW_KEYS, ''); foreach ($raw as $k => $v) $raw[$k] = (string)($f[$k] ?? '');
    $db->prepare("INSERT INTO import_pending (batch_id, file, line, reason, detail, raw_json, cands, wcands) VALUES (0,?,?,'name',?,?,?,?)")->execute([(string)$r['batch'], (int)$r['line'], '名稱疑似同筆（上午版暫停的列）', json_encode($raw, JSON_UNESCAPED_UNICODE), $r['cands'], $r['wcands']]);
    $db->prepare("UPDATE id_pending SET status = 'moved' WHERE id = ?")->execute([$r['id']]);
  }
  $done = true;
}
// CSV 一列 → 統一欄位的原始文字（編輯後新增也用這個格式）
function imp_raw(array $row, array $map): array { $o = []; foreach (IMP_RAW_KEYS as $k) $o[$k] = isset($map[$k]) ? trim((string)($row[$map[$k]] ?? '')) : ''; return $o; }
function imp_fields(array $raw): array { return sake_csv_fields(array_values($raw), array_flip(array_keys($raw))); }
function imp_ml($v): string { return $v === null ? '' : (string)(int)$v; }

// 一列的判斷：['cls' => new／dup／pend, 'reason', 'detail', 'f', 'bid', 'sake', 'cands', 'wcands']（只讀，不寫資料庫）
// $seen：同一份檔案前面已判為新增的鍵，避免檔案內重複
function imp_plan(PDO $db, array $raw, array &$seen, ?int $forceBrand = null): array {
  $o = ['cls' => 'pend', 'reason' => '', 'detail' => '', 'f' => null, 'bid' => null, 'sake' => '', 'cands' => [], 'wcands' => []];
  [$f, $why] = imp_fields($raw); if (!$f) return ['reason' => 'bad', 'detail' => $why] + $o;
  $o['f'] = $f; $nn = sake_norm($f['name']); $ml = imp_ml($f['ml']);
  if ($f['source_id'] !== '') { $q = $db->prepare('SELECT id FROM sakes WHERE source = ? AND source_id = ?'); $q->execute([$f['source'], $f['source_id']]); if ($x = $q->fetchColumn()) return ['cls' => 'dup', 'sake' => (string)$x, 'detail' => '同資料來源＋來源編號'] + $o; }
  $jan = [];
  if ($f['jan'] !== '') {
    $q = $db->prepare('SELECT id, name, ml FROM sakes WHERE jan = ?'); $q->execute([$f['jan']]); $jan = $q->fetchAll();
    foreach ($jan as $s) if (sake_norm((string)$s['name']) === $nn) return ['cls' => 'dup', 'sake' => (string)$s['id'], 'detail' => '同 JAN'] + $o;
    if (isset($seen['jan:' . $f['jan']])) return ['cls' => 'dup', 'detail' => '檔案內重複（同第 ' . $seen['jan:' . $f['jan']] . ' 列的 JAN）'] + $o;
  }
  if ($forceBrand) $bid = $forceBrand;
  else {
    $bj = $f['brand_ja'] !== '' ? $f['brand_ja'] : $f['brand']; $wj = $f['brewery_ja'] !== '' ? $f['brewery_ja'] : $f['brewery'];
    $m = id_match($db, $bj, $f['brand'], $wj, $f['brewery'], $f['pref']);
    if (isset($m['fail'])) return (strpos($m['fail'], '請填酒造') !== false || strpos($m['fail'], '請填縣') !== false ? ['reason' => 'nobrew'] : ['reason' => 'bad']) + ['detail' => $m['fail']] + $o;
    if (isset($m['hold'])) return ['reason' => 'name', 'detail' => '名稱疑似同筆：酒造「' . $wj . '」／銘柄「' . $bj . '」和站上的寫法很像但不完全相同', 'cands' => $m['hold'], 'wcands' => $m['wcands']] + $o;
    if (isset($m['new'])) return $m['new'] ? ['reason' => 'nobrand', 'detail' => '站上有這間酒造（編號 ' . $m['new'] . '），沒有銘柄「' . $bj . '」', 'wcands' => [$m['new']]] + $o : ['reason' => 'nobrew', 'detail' => '站上找不到酒造「' . $wj . '」'] + $o;
    $bid = (int)$m['brand'];
  }
  $o['bid'] = $bid;
  // JAN 相同但酒款名不同：疑似重複（不自動合併、不自動新建）
  if ($jan) return ['reason' => 'dup', 'detail' => 'JAN 衝突：站上 ' . $jan[0]['id'] . '「' . $jan[0]['name'] . '」同 JAN、酒款名不同', 'cands' => array_map('strval', array_column($jan, 'id'))] + $o;
  // 複合鍵：同銘柄（＝同酒造＋銘柄）＋酒款名＋容量
  $q = $db->prepare('SELECT id, name, ml, jan FROM sakes WHERE brand_id = ?'); $q->execute([$bid]);
  foreach ($q->fetchAll() as $s) {
    if (sake_norm((string)$s['name']) !== $nn) continue;
    $sm = imp_ml($s['ml']);
    if ($sm === $ml) {
      if ($f['jan'] !== '' && (string)$s['jan'] !== '' && (string)$s['jan'] !== $f['jan']) return ['reason' => 'dup', 'detail' => '複合鍵相同但 JAN 不同：站上 ' . $s['id'] . ' 的 JAN 是 ' . $s['jan'], 'cands' => [(string)$s['id']]] + $o;
      return ['cls' => 'dup', 'sake' => (string)$s['id'], 'detail' => '同酒造＋銘柄＋酒款名＋容量'] + $o;
    }
    if ($sm === '' || $ml === '') return ['reason' => 'dup', 'detail' => '鍵值部分一致：站上 ' . $s['id'] . ' 同名，容量一邊空白', 'cands' => [(string)$s['id']]] + $o;
  }
  $k = $bid . '|' . $nn . '|' . $ml;
  if (isset($seen[$k])) return ['cls' => 'dup', 'detail' => '檔案內重複（同第 ' . $seen[$k] . ' 列）'] + $o;
  return ['cls' => 'new'] + $o;
}
function imp_insert(PDO $db, array $f, int $bid, string $batch): string {
  $id = next_sake_id($db, $bid); $seq = (int)$db->query('SELECT COALESCE(MAX(seq), -1) + 1 FROM sakes')->fetchColumn();
  $db->prepare("INSERT INTO sakes (id, seq, brand_id, name, name_ja, grade, polish, abv, ml, rice, smv, acidity, yeast, jan, summary, notes, status, seen, source, source_id, touched_at, batch) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,'','pending',0,?,?,?,?)")
    ->execute([$id, $seq, $bid, $f['name'], $f['name_ja'], $f['grade'], $f['polish'], $f['abv'], $f['ml'], $f['rice'], $f['smv'], $f['acidity'], $f['yeast'], $f['jan'], $f['summary'], $f['source'], $f['source_id'], date('Y-m-d H:i:s'), mb_substr($batch, 0, 100, 'UTF-8')]);
  return $id;
}
function imp_label(array $b): string { return '#' . (int)$b['id'] . ' ' . $b['file']; }

// 預覽（不寫酒款）或確認寫入；回傳報告
function imp_run(PDO $db, array $b, bool $write, string $me): array {
  $rows = sake_csv_rows((string)$b['raw']); if (count($rows) < 2) throw new DomainException('檔案裡沒有資料列');
  $map = sake_csv_map($rows[0]);
  foreach (['source' => '資料來源', 'brand' => '銘柄', 'name' => '酒款名'] as $k => $t) if (!isset($map[$k])) throw new DomainException('找不到「' . $t . '」欄（第一列要是欄位名稱）');
  if (count($rows) - 1 > SAKE_CSV_MAX_ROWS) throw new DomainException('一次最多 ' . SAKE_CSV_MAX_ROWS . ' 列');
  $seen = []; $rep = []; $n = ['rows' => 0, 'new' => 0, 'dup' => 0, 'sus' => 0, 'pend' => 0, 'written' => 0]; $label = imp_label($b);
  foreach (array_slice($rows, 1) as $i => $row) {
    $line = $i + 2; if (count(array_filter($row, function ($v) { return trim((string)$v) !== ''; })) === 0) continue;
    $n['rows']++; $raw = imp_raw($row, $map); $p = imp_plan($db, $raw, $seen);
    $target = '';
    if ($p['cls'] === 'new') {
      $n['new']++;
      if ($write) { $target = imp_insert($db, $p['f'], (int)$p['bid'], $label); $n['written']++; }
      else $target = '銘柄 ' . $p['bid'];
      $seen[$p['bid'] . '|' . sake_norm($p['f']['name']) . '|' . imp_ml($p['f']['ml'])] = $line; if ($p['f']['jan'] !== '') $seen['jan:' . $p['f']['jan']] = $line;
    } elseif ($p['cls'] === 'dup') { $n['dup']++; $target = $p['sake']; }
    else {
      $n['pend']++; if ($p['reason'] === 'dup') $n['sus']++;
      if ($write) {
        $rj = json_encode($raw, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $q = $db->prepare("SELECT id FROM import_pending WHERE status = 'pending' AND raw_json = ?"); $q->execute([$rj]);
        if (!($target = (string)($q->fetchColumn() ?: ''))) {
          $db->prepare('INSERT INTO import_pending (batch_id, file, line, reason, detail, raw_json, bid, cands, wcands) VALUES (?,?,?,?,?,?,?,?,?)')->execute([$b['id'], $b['file'], $line, $p['reason'], mb_substr($p['detail'], 0, 300, 'UTF-8'), $rj, $p['bid'], implode(',', $p['cands']), implode(',', $p['wcands'])]);
          $target = (string)$db->lastInsertId();
        }
        $target = '待處理 #' . $target;
      }
    }
    $rep[] = [$line, $p['cls'], $p['reason'], $p['detail'], $target, trim(($p['f']['brewery'] ?? $raw['brewery']) . '／' . ($p['f']['brand'] ?? $raw['brand']) . '／' . ($p['f']['name'] ?? $raw['name']) . (($p['f']['ml'] ?? '') !== '' && ($p['f']['ml'] ?? null) !== null ? ' ' . $p['f']['ml'] . 'ml' : ''))];
  }
  return [$n, $rep];
}
function imp_report_html(array $b, array $rep): string {
  $cls = ['new' => '新增', 'dup' => '重複跳過', 'pend' => '待處理'];
  $o = '';
  foreach (['pend' => '沒有寫入、進「匯入待處理」的列', 'dup' => '重複跳過的列（站上已經有，不覆蓋）', 'new' => '新增的列'] as $c => $title) {
    $l = array_values(array_filter($rep, function ($r) use ($c) { return $r[1] === $c; })); if (!$l) continue;
    $o .= '<details' . ($c === 'pend' ? ' open' : '') . '><summary>' . $title . '（' . count($l) . '）</summary><table><tr><th>列號</th><th>內容</th>' . ($c === 'pend' ? '<th>原因</th>' : '') . '<th>說明</th><th>' . ($c === 'new' ? '寫入' : '對到') . '</th></tr>';
    foreach (array_slice($l, 0, 2000) as $r) {
      $t = (string)$r[4]; $tl = preg_match('/^\d{6}-\d{3}$/D', $t) ? '<a href="/manage/?p=data&amp;e=sakes&amp;id=' . h($t) . '" target="_blank">' . h($t) . '</a>' : h($t);
      $o .= '<tr><td>' . (int)$r[0] . '</td><td>' . h($r[5]) . '</td>' . ($c === 'pend' ? '<td>' . h(IMP_REASONS[$r[2]] ?? $r[2]) . '</td>' : '') . '<td>' . h($r[3]) . '</td><td>' . $tl . '</td></tr>';
    }
    $o .= '</table></details>';
  }
  return $o;
}
function imp_counts_html(array $b, bool $done): string {
  return '<p class="tr-sum"><span>新增 <b>' . (int)$b['n_new'] . '</b></span><span>重複跳過 <b>' . (int)$b['n_dup'] . '</b></span><span' . ($b['n_sus'] ? ' class="bad"' : '') . '>疑似重複 <b>' . (int)$b['n_sus'] . '</b></span><span' . ($b['n_pend'] ? ' class="bad"' : '') . '>進待處理（含疑似重複）<b>' . (int)$b['n_pend'] . '</b></span>' . ($done ? '<span>實際寫入 <b>' . (int)$b['n_written'] . '</b></span>' : '') . '</p>';
}
function imp_batch(PDO $db, int $id): ?array { $q = $db->prepare('SELECT * FROM import_batches WHERE id = ?'); $q->execute([$id]); return $q->fetch() ?: null; }
function imp_total(PDO $db): array { $o = ['sakes' => 0, 'brands' => 0, 'breweries' => 0]; foreach ($o as $t => $v) $o[$t] = (int)$db->query($t === 'sakes' ? 'SELECT COUNT(*) FROM sakes' : "SELECT COUNT(*) FROM `$t` WHERE seq IS NOT NULL AND merged_into IS NULL")->fetchColumn(); return $o; }

// ---- 匯入頁（上傳 → 預覽 → 確認）----
function imp_upload_page(PDO $db, string $me, string $csrf, bool $isPost): void {
  imp_ready($db); $out = '';
  if (!$isPost && ($_GET['sample'] ?? '') === '1') sake_csv_sample();
  if ($isPost && post('do') === 'imp_confirm') {
    $b = imp_batch($db, (int)post('id', 12)); if (!$b || $b['status'] !== 'preview') go('p=sakeimport', '這批已經處理過了。');
    $db->beginTransaction(); $now = date('Y-m-d H:i:s');
    try {
      [$n, $rep] = imp_run($db, $b, true, $me);
      $db->prepare("UPDATE import_batches SET status = 'done', raw = '', n_rows = ?, n_new = ?, n_dup = ?, n_sus = ?, n_pend = ?, n_written = ?, report = ?, done_at = NOW() WHERE id = ? AND status = 'preview'")->execute([$n['rows'], $n['new'], $n['dup'], $n['sus'], $n['pend'], $n['written'], json_encode($rep, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $b['id']]);
      if ($n['written']) $db->prepare("INSERT INTO settings (k, v) VALUES ('sake_import_at', ?) ON DUPLICATE KEY UPDATE v = VALUES(v)")->execute([$now]); // 「本次有異動」＝最近一次真的有寫入的匯入
      audit_any($db, $me, '匯入酒款清單', 'import_batches:' . $b['id'], null, ['檔名' => $b['file'], '新增' => $n['new'], '重複跳過' => $n['dup'], '疑似重複' => $n['sus'], '進待處理' => $n['pend'], '實際寫入' => $n['written']]);
      $db->commit();
    } catch (DomainException $e) { $db->rollBack(); go('p=sakeimport', '沒有匯入：' . $e->getMessage() . '。'); }
    catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); go('p=sakeimport', '沒有匯入：資料庫發生錯誤，整份檔案都沒有寫入。'); }
    go('p=imports&id=' . $b['id'], '已寫入 ' . $n['written'] . ' 支新酒款（草稿）；重複 ' . $n['dup'] . ' 支跳過；' . $n['pend'] . ' 列進「匯入待處理」。');
  }
  if ($isPost && post('do') === 'imp_cancel') { $db->prepare("UPDATE import_batches SET status = 'cancel', raw = '' WHERE id = ? AND status = 'preview'")->execute([(int)post('id', 12)]); go('p=sakeimport', '已取消，這批沒有寫入任何資料。'); }
  if ($isPost) {
    $u = $_FILES['csv'] ?? null;
    if (!is_array($u) || ($u['error'] ?? 1) !== UPLOAD_ERR_OK || !is_uploaded_file((string)$u['tmp_name'])) $out = '<p class="msg bad">請選擇 CSV 檔案。</p>';
    elseif ((int)$u['size'] > 3000000) $out = '<p class="msg bad">檔案太大，請小於 3 MB（約 5,000 列）。</p>';
    else {
      $file = trim(mb_substr((string)preg_replace('#[\x00-\x1F\x7F<>"\\\\/]#u', '', basename((string)($u['name'] ?? ''))), 0, 100, 'UTF-8')); if ($file === '') $file = '匯入 ' . date('Y-m-d H:i');
      $raw = (string)file_get_contents((string)$u['tmp_name']);
      try {
        sake_csv_rows($raw); // 編碼檢查
        $db->prepare("INSERT INTO import_batches (username, file, raw, report) VALUES (?,?,?,'')")->execute([$me, $file, $raw]); $b = imp_batch($db, (int)$db->lastInsertId());
        [$n, $rep] = imp_run($db, $b, false, $me);
        $db->prepare('UPDATE import_batches SET n_rows = ?, n_new = ?, n_dup = ?, n_sus = ?, n_pend = ?, report = ? WHERE id = ?')->execute([$n['rows'], $n['new'], $n['dup'], $n['sus'], $n['pend'], json_encode($rep, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $b['id']]);
        go('p=sakeimport&preview=' . $b['id']);
      } catch (DomainException $e) { if (isset($b)) $db->prepare("UPDATE import_batches SET status = 'cancel', raw = '' WHERE id = ?")->execute([$b['id']]); $out = '<p class="msg bad">沒有匯入：' . h($e->getMessage()) . '。</p>'; }
    }
  }
  if (isset($_GET['preview']) && ($b = imp_batch($db, (int)$_GET['preview'])) && $b['status'] === 'preview') {
    $rep = json_decode((string)$b['report'], true) ?: []; $tot = imp_total($db);
    page('匯入預覽：' . $b['file'], '<p><a href="?p=sakeimport">← 回匯入</a></p><div class="card warn"><h2>預覽（還沒有寫入）</h2>' . imp_counts_html($b, false)
      . '<p>共 ' . (int)$b['n_rows'] . ' 列。按「確認寫入」才會寫入「新增」那批（一律是草稿）；重複的跳過、不覆蓋站上資料；其他列進「匯入待處理」等人工判斷。</p>'
      . '<p class="muted">目前全站：酒款 ' . $tot['sakes'] . '、銘柄 ' . $tot['brands'] . '、酒造 ' . $tot['breweries'] . '。確認後酒款會變成 ' . ($tot['sakes'] + (int)$b['n_new']) . '；銘柄、酒造不會自動新增。</p>'
      . '<form method="post" class="row">' . $csrf . '<input type="hidden" name="id" value="' . (int)$b['id'] . '"><button name="do" value="imp_confirm" class="ok" data-confirm="確定寫入 ' . (int)$b['n_new'] . ' 支新酒款（草稿）？">確認寫入</button><button name="do" value="imp_cancel">取消，不匯入</button></form></div>'
      . imp_report_html($b, $rep));
  }
  $cols = []; foreach (SAKE_CSV_COLS as $k => $nm) $cols[] = '<code>' . h($nm[0]) . '</code>';
  $np = (int)$db->query("SELECT COUNT(*) FROM import_pending WHERE status = 'pending'")->fetchColumn();
  page('匯入酒款清單', '<p class="tr-links"><a href="?p=data&amp;e=sakes">← 回酒款</a><a href="?p=imports">匯入批次紀錄</a><a href="?p=pending">匯入待處理（' . $np . '）</a><a href="?p=dupscan">全庫重複檢查</a></p>' . $out
    . '<form method="post" enctype="multipart/form-data" class="card">' . $csrf . '<label>CSV 檔案（UTF-8，第一列是欄位名稱）<input type="file" name="csv" accept=".csv,text/csv" required></label><button class="ok">上傳並預覽（還不會寫入）</button></form>'
    . '<p><a class="dl" href="/manage/?p=sakeimport&amp;sample=1" download>⬇ 下載範例 CSV</a>　用 Excel 打開、照欄位填好，另存成「CSV UTF-8」再上傳。</p>'
    . '<div class="card"><h2>怎麼比對</h2><p>可以用的欄位：' . implode('、', $cols) . '。<b>資料來源、銘柄、酒款名</b>必填。</p>'
    . '<ul><li>同一支酒（由強到弱）：資料來源＋來源編號 → JAN 碼 → 酒造＋銘柄＋酒款名＋容量。容量不同（720／1800）算不同支。</li>'
    . '<li>比對前會正規化：新舊字體（黒→黑、沢→澤、禄→祿、寿→壽、舗→鋪…）、公司型態（株式会社…）、全半形、空白。只用來比對，站上名稱不會被改。</li>'
    . '<li>重複的一律跳過、不覆蓋；JAN 相同但名稱不同、或名稱容量相同但 JAN 不同 → 疑似重複，進「匯入待處理」。</li>'
    . '<li>銘柄、酒造要完全對上（同縣）才寫入；字形不同、站上沒有的酒造或銘柄 → 進「匯入待處理」，不自動新建、不自動合併。</li>'
    . '<li>同一份檔案再匯一次，預覽會是「新增 0、重複跳過＝全部」。</li></ul></div>');
}

// ---- 匯入待處理 ----
function imp_pend_row(PDO $db, int $id): ?array { $q = $db->prepare('SELECT * FROM import_pending WHERE id = ? FOR UPDATE'); $q->execute([$id]); return $q->fetch() ?: null; }
function imp_done(PDO $db, array $p, string $status, string $action, string $target, string $note, string $me, ?array $before = null, ?array $after = null): void {
  $j = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
  $db->prepare('UPDATE import_pending SET status = ?, action = ?, target = ?, note = ?, before_json = ?, after_json = ?, done_by = ?, done_at = NOW() WHERE id = ?')
    ->execute([$status, $action, mb_substr($target, 0, 40, 'UTF-8'), mb_substr($note, 0, 300, 'UTF-8'), $before ? json_encode($before, $j) : null, $after ? json_encode($after, $j) : null, $me, $p['id']]);
  audit_any($db, $me, '匯入待處理：' . IMP_ACTIONS[$action], 'import_pending:' . $p['id'], ['原因' => IMP_REASONS[$p['reason']] ?? $p['reason'], '列' => $p['file'] . ' 第 ' . $p['line'] . ' 列'], ['結果' => $target, '說明' => $note]);
}
// 把一筆寫進某個銘柄（寫之前再查一次重複）；回傳 [目標, 說明]
function imp_put(PDO $db, array $p, array $raw, int $bid, string $label): array {
  $seen = []; $x = imp_plan($db, $raw, $seen, $bid);
  if ($x['cls'] === 'dup' && $x['sake'] !== '') return [$x['sake'], '站上已經有同一支（' . $x['detail'] . '），沒有新增'];
  if ($x['cls'] === 'pend') throw new DomainException($x['detail']);
  return [imp_insert($db, $x['f'], $bid, $label), '已新增（草稿）'];
}
function imp_pend_label(array $p): string { return ($p['batch_id'] ? '#' . (int)$p['batch_id'] . ' ' : '') . $p['file'] . ' 第 ' . (int)$p['line'] . ' 列（待處理）'; }
// 一筆的操作；$arg：改掛的目標（b銘柄編號、s酒款編號）或略過原因
function imp_act(PDO $db, int $id, string $act, string $arg, string $me): string {
  $p = imp_pend_row($db, $id); if (!$p || $p['status'] !== 'pending') return '第 ' . $id . ' 筆已經處理過';
  $raw = json_decode((string)$p['raw_json'], true) ?: []; id_all($db, true); // 前一筆可能剛建了酒造／銘柄
  if ($act === 'skip') { imp_done($db, $p, 'skipped', 'skip', '', $arg, $me); return ''; }
  if ($act === 'attach') {
    if (preg_match('/^s?(\d{6}-\d{3})$/D', $arg, $m)) { // 和站上某一支是同一支：不寫入
      $q = $db->prepare('SELECT id FROM sakes WHERE id = ?'); $q->execute([$m[1]]); if (!$q->fetchColumn()) return '酒款 ' . $m[1] . ' 不存在';
      imp_done($db, $p, 'done', 'attach', $m[1], '確認是站上同一支，沒有新增', $me); return '';
    }
    if (!preg_match('/^b?(\d{1,9})$/D', $arg, $m)) return '請填銘柄編號（例 b371 或 371）或酒款編號（例 000371-001）';
    $q = $db->prepare('SELECT b.id, b.name, w.name wn, w.area_id FROM brands b JOIN breweries w ON w.id = b.brewery_id WHERE b.id = ? AND b.seq IS NOT NULL AND b.merged_into IS NULL'); $q->execute([(int)$m[1]]); $b = $q->fetch();
    if (!$b) return '銘柄 ' . $m[1] . ' 不存在';
    try { [$t, $note] = imp_put($db, $p, $raw, (int)$b['id'], imp_pend_label($p)); } catch (DomainException $e) { return '第 ' . $id . ' 筆：' . $e->getMessage(); }
    // 名稱疑似同筆、缺銘柄：記住這個寫法，下次匯入直接對上
    if (in_array($p['reason'], ['name', 'nobrand', 'nobrew'], true)) {
      $bj = $raw['brand_ja'] !== '' ? $raw['brand_ja'] : $raw['brand']; $wj = $raw['brewery_ja'] !== '' ? $raw['brewery_ja'] : $raw['brewery'];
      if (id_key($wj) !== '' && id_key($bj) !== '') {
        $db->prepare('REPLACE INTO id_alias (area_id, brew_key, brand_key, brand_id, username) VALUES (?,?,?,?,?)')->execute([(int)id_area($db, $raw['pref']), id_key($wj), id_key($bj), (int)$b['id'], $me]);
        $db->prepare("INSERT INTO id_links (kind, own_id, sakenowa_id, action, username, note) VALUES ('brand', ?, NULL, 'confirm', ?, ?)")->execute([(int)$b['id'], $me, mb_substr('匯入寫法「' . $wj . '／' . $bj . '」確認是同一個', 0, 200, 'UTF-8')]);
      }
    }
    imp_done($db, $p, 'done', 'attach', $t, '改掛銘柄 ' . $b['id'] . '：' . $note, $me); return '';
  }
  if ($act === 'create') {
    [$f, $why] = imp_fields($raw); if (!$f) return '第 ' . $id . ' 筆欄位有問題（' . $why . '），請用「編輯後新增」';
    $bid = $p['bid'] !== null ? (int)$p['bid'] : 0; $made = [];
    if (!$bid) { $seen = []; $x = imp_plan($db, $raw, $seen); if ($x['bid']) $bid = (int)$x['bid']; } // 同一批前面已經建好的酒造／銘柄
    if (!$bid) { // 連同缺的酒造、銘柄一起建（杉玉錄自己的編號，Sakenowa 編號留空）
      $area = id_area($db, $f['pref']); $bj = $f['brand_ja'] !== '' ? $f['brand_ja'] : $f['brand']; $wj = $f['brewery_ja'] !== '' ? $f['brewery_ja'] : $f['brewery'];
      if ($wj === '') return '第 ' . $id . ' 筆沒有酒造名，請用「編輯後新增」';
      $wk = array_values(array_filter(array_unique([id_key($wj), id_key($f['brewery'])]), 'strlen')); $w = 0;
      foreach (id_all($db, true)['w'] as $r) if (($area === null || (int)$r['aid'] === $area) && (in_array(id_key($r['name']), $wk, true) || in_array(id_key($r['zh']), $wk, true))) { $w = (int)$r['id']; break; }
      if (!$w) { if (!$area) return '第 ' . $id . ' 筆要建新酒造但沒有縣，請用「編輯後新增」補上縣'; $w = id_new_brewery($db, $wj, $f['brewery'], $area, sake_csv_origin($f), $me); $made[] = '酒造 ' . $w; }
      $bid = id_new_brand($db, $bj, $f['brand'], $w, sake_csv_origin($f), $me); $made[] = '銘柄 ' . $bid;
    }
    if ($p['reason'] === 'dup') { $t = imp_insert($db, $f, $bid, imp_pend_label($p)); imp_done($db, $p, 'done', 'create', $t, '確認是不同支，已新增（草稿）', $me); return ''; }
    try { [$t, $note] = imp_put($db, $p, $raw, $bid, imp_pend_label($p)); } catch (DomainException $e) { return '第 ' . $id . ' 筆：' . $e->getMessage(); }
    imp_done($db, $p, 'done', 'create', $t, ($made ? '新建' . implode('、', $made) . '；' : '') . $note, $me); return '';
  }
  return '不明的操作';
}

function imp_pending_page(PDO $db, string $me, string $csrf, bool $isPost): void {
  imp_ready($db);
  $fb = (int)($_REQUEST['batch'] ?? 0); $fr = (string)($_REQUEST['reason'] ?? ''); if (!isset(IMP_REASONS[$fr])) $fr = ''; $hist = ($_REQUEST['view'] ?? '') === 'done';
  $back = 'p=pending' . ($fb ? '&batch=' . $fb : '') . ($fr !== '' ? '&reason=' . $fr : '') . ($hist ? '&view=done' : '');
  if ($isPost) {
    $do = post('do'); $err = []; $ok = 0;
    if ($do === 'pend_edit') {
      $id = (int)post('id', 12); $raw = []; foreach (IMP_RAW_KEYS as $k) $raw[$k] = trim(post('f_' . $k, 300));
      $db->beginTransaction();
      try {
        $p = imp_pend_row($db, $id); if (!$p || $p['status'] !== 'pending') throw new DomainException('這筆已經處理過');
        $old = json_decode((string)$p['raw_json'], true) ?: []; $seen = []; $x = imp_plan($db, $raw, $seen);
        if ($x['cls'] === 'new') { $t = imp_insert($db, $x['f'], (int)$x['bid'], imp_pend_label($p)); imp_done($db, $p, 'done', 'edit', $t, '修改後新增（草稿）', $me, $old, $raw); }
        elseif ($x['cls'] === 'dup') imp_done($db, $p, 'done', 'edit', $x['sake'], '修改後和站上同一支（' . $x['detail'] . '），沒有新增', $me, $old, $raw);
        else { $db->prepare('UPDATE import_pending SET raw_json = ?, reason = ?, detail = ?, bid = ?, cands = ?, wcands = ? WHERE id = ?')->execute([json_encode($raw, JSON_UNESCAPED_UNICODE), $x['reason'], mb_substr($x['detail'], 0, 300, 'UTF-8'), $x['bid'], implode(',', $x['cands']), implode(',', $x['wcands']), $id]); $db->commit(); go('p=pending&edit=' . $id, '已存檔，但還沒有新增：' . $x['detail'] . '。'); }
        $db->commit();
      } catch (DomainException $e) { $db->rollBack(); go($back, '沒有變更：' . $e->getMessage() . '。'); }
      catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); go($back, '沒有變更：資料庫發生錯誤。'); }
      go($back, '已處理。');
    }
    $ids = array_values(array_unique(array_map('intval', is_array($_POST['ids'] ?? null) ? $_POST['ids'] : [post('id', 12)])));
    $ids = array_filter($ids); if (!$ids) go($back, '請先勾選。');
    $act = post('act', 10); if (!isset(IMP_ACTIONS[$act]) || $act === 'edit') go($back, '請選操作。');
    $arg = $act === 'skip' ? trim(post('note', 300)) : trim(post('target', 20));
    foreach ($ids as $id) {
      $db->beginTransaction();
      try { $e = imp_act($db, $id, $act, $arg, $me); if ($e === '') { $db->commit(); $ok++; } else { $db->rollBack(); $err[] = $e; } }
      catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); $err[] = '第 ' . $id . ' 筆：資料庫發生錯誤'; }
    }
    go($back, IMP_ACTIONS[$act] . '：完成 ' . $ok . ' 筆' . ($err ? '；沒有處理 ' . count($err) . ' 筆（' . implode('；', array_slice($err, 0, 5)) . '）' : '') . '。');
  }
  $np = (int)$db->query("SELECT COUNT(*) FROM import_pending WHERE status = 'pending'")->fetchColumn();
  $head = '<p class="tr-links"><a href="?p=data&amp;e=sakes">← 回酒款</a><a href="?p=sakeimport">匯入酒款清單</a><a href="?p=imports">匯入批次紀錄</a><a href="?p=pending"' . (!$hist ? ' aria-current="page"' : '') . '>未處理（' . $np . '）</a><a href="?p=pending&amp;view=done"' . ($hist ? ' aria-current="page"' : '') . '>處理紀錄</a><a href="?p=dupscan">全庫重複檢查</a></p>';
  // 編輯後新增
  if (!$hist && isset($_GET['edit'])) {
    $q = $db->prepare("SELECT * FROM import_pending WHERE id = ? AND status = 'pending'"); $q->execute([(int)$_GET['edit']]); $p = $q->fetch();
    if (!$p) go('p=pending', '這筆已經處理過了。');
    $raw = json_decode((string)$p['raw_json'], true) ?: []; $fs = '';
    foreach (IMP_RAW_KEYS as $k) $fs .= '<label>' . h(IMP_RAW_LABEL[$k]) . '<input name="f_' . $k . '" value="' . h($raw[$k] ?? '') . '" maxlength="300"></label>';
    page('匯入待處理：編輯後新增', $head . '<form method="post" class="card">' . $csrf . '<input type="hidden" name="do" value="pend_edit"><input type="hidden" name="id" value="' . (int)$p['id'] . '">'
      . '<p>' . h(imp_pend_label($p)) . '　<b>' . h(IMP_REASONS[$p['reason']] ?? $p['reason']) . '</b>：' . h($p['detail']) . '</p><p class="hint">例如把酒造名改成站上的寫法。存檔後會重新比對：對得上就新增（草稿），站上已經有就不新增，還有問題會留在這裡並說明原因。修改前後都會留紀錄。</p>'
      . $fs . '<button class="ok">存檔並新增</button></form>');
  }
  $w = ['status ' . ($hist ? "<> 'pending'" : "= 'pending'")]; $a = [];
  if ($fb) { $w[] = 'batch_id = ?'; $a[] = $fb; } if ($fr !== '') { $w[] = 'reason = ?'; $a[] = $fr; }
  $q = $db->prepare('SELECT * FROM import_pending WHERE ' . implode(' AND ', $w) . ' ORDER BY ' . ($hist ? 'done_at DESC' : 'reason, id') . ' LIMIT 500'); $q->execute($a); $rows = $q->fetchAll();
  $bs = $db->query("SELECT batch_id, MAX(file) file, SUM(status = 'pending') n FROM import_pending GROUP BY batch_id ORDER BY batch_id DESC")->fetchAll();
  $bo = '<option value="">全部批次</option>'; foreach ($bs as $x) $bo .= '<option value="' . (int)$x['batch_id'] . '"' . ((int)$x['batch_id'] === $fb ? ' selected' : '') . '>' . h(($x['batch_id'] ? '#' . (int)$x['batch_id'] . ' ' : '') . $x['file']) . '（未處理 ' . (int)$x['n'] . '）</option>';
  $ro = '<option value="">全部原因</option>'; foreach (IMP_REASONS as $k => $t) { $c = (int)$db->query("SELECT COUNT(*) FROM import_pending WHERE status = 'pending' AND reason = '$k'")->fetchColumn(); $ro .= '<option value="' . $k . '"' . ($k === $fr ? ' selected' : '') . '>' . h($t) . '（' . $c . '）</option>'; }
  $b = $head . '<form method="get" class="tr-tools"><input type="hidden" name="p" value="pending">' . ($hist ? '<input type="hidden" name="view" value="done">' : '') . '<select name="batch" aria-label="批次">' . $bo . '</select><select name="reason" aria-label="原因">' . $ro . '</select><button>篩選</button></form>';
  if ($hist) {
    $b .= '<table><tr><th>處理時間</th><th>列</th><th>原因</th><th>操作</th><th>結果</th><th>說明</th><th>處理者</th></tr>';
    foreach ($rows as $p) {
      $t = (string)$p['target']; $tl = preg_match('/^\d{6}-\d{3}$/D', $t) ? '<a href="/manage/?p=data&amp;e=sakes&amp;id=' . h($t) . '">' . h($t) . '</a>' : h($t);
      $chg = ''; if ($p['before_json'] && $p['after_json']) { $o1 = json_decode($p['before_json'], true) ?: []; $o2 = json_decode($p['after_json'], true) ?: []; foreach ($o2 as $k => $v) if ((string)($o1[$k] ?? '') !== (string)$v) $chg .= '<br><small>' . h(IMP_RAW_LABEL[$k] ?? $k) . '：' . h($o1[$k] ?? '') . ' → ' . h($v) . '</small>'; }
      $b .= '<tr><td>' . h($p['done_at']) . '</td><td>' . h(imp_pend_label($p)) . '</td><td>' . h(IMP_REASONS[$p['reason']] ?? $p['reason']) . '</td><td>' . h(IMP_ACTIONS[$p['action']] ?? $p['action']) . '</td><td>' . $tl . '</td><td>' . h($p['note']) . $chg . '</td><td>' . h($p['done_by']) . '</td></tr>';
    }
    page('匯入待處理：處理紀錄', $b . '</table>' . ($rows ? '' : '<p class="muted">還沒有處理紀錄。</p>'));
  }
  if (!$rows) page('匯入待處理', $b . '<p class="muted">沒有待處理的列。</p>');
  $b .= '<form method="post" id="pbulk" class="card bulk-bar">' . $csrf . '<input type="hidden" name="batch" value="' . $fb . '"><input type="hidden" name="reason" value="' . h($fr) . '">'
    . '<label class="ck"><input type="checkbox" data-checkall="ids[]"> 全選這頁（' . count($rows) . ' 筆）</label>'
    . '<label>勾選的這些<select name="act"><option value="attach">改掛既有</option><option value="create">確認新增</option><option value="skip">略過</option></select></label>'
    . '<label>改掛到（銘柄編號例 371，或酒款編號例 000371-001）<input name="target" maxlength="20"></label><label>略過原因（可留空）<input name="note" maxlength="300"></label>'
    . '<button class="ok" data-confirm-n="ids[]" data-msg="確定對勾選的 {n} 筆執行「{a}」？">執行</button></form>';
  foreach ($rows as $p) {
    $raw = json_decode((string)$p['raw_json'], true) ?: [];
    $q1 = ''; foreach (array_filter(explode(',', $p['cands']), 'strlen') as $c) {
      if (preg_match('/^\d{6}-\d{3}$/D', $c)) { $s = $db->prepare('SELECT s.id, s.name, s.ml, s.jan, b.zh bz FROM sakes s JOIN brands b ON b.id = s.brand_id WHERE s.id = ?'); $s->execute([$c]); if ($x = $s->fetch()) $q1 .= '<button name="target" value="' . h($x['id']) . '" class="sm">是同一支：' . h($x['bz'] . '／' . $x['name'] . ($x['ml'] ? ' ' . $x['ml'] . 'ml' : '') . ($x['jan'] ? '／JAN ' . $x['jan'] : '')) . '（' . h($x['id']) . '）</button>'; }
      else { $s = $db->prepare('SELECT b.id, b.zh, b.name, w.zh wz, a.zh az FROM brands b JOIN breweries w ON w.id = b.brewery_id JOIN areas a ON a.id = w.area_id WHERE b.id = ?'); $s->execute([(int)$c]); if ($x = $s->fetch()) $q1 .= '<button name="target" value="b' . (int)$x['id'] . '" class="sm">改掛到：' . h($x['wz'] . '／' . $x['zh']) . '・' . h($x['az']) . '（銘柄 ' . (int)$x['id'] . '）</button>'; }
    }
    if ($p['reason'] === 'nobrand' || ($p['reason'] === 'name' && !$p['cands'])) foreach (array_filter(explode(',', $p['wcands']), 'strlen') as $c) { $s = $db->prepare('SELECT b.id, b.zh FROM brands b WHERE b.brewery_id = ? AND b.seq IS NOT NULL AND b.merged_into IS NULL ORDER BY b.seq LIMIT 8'); $s->execute([(int)$c]); foreach ($s as $x) $q1 .= '<button name="target" value="b' . (int)$x['id'] . '" class="sm">改掛到同酒造的：' . h($x['zh']) . '（銘柄 ' . (int)$x['id'] . '）</button>'; }
    $b .= '<div class="card pd"><label class="ck"><input type="checkbox" name="ids[]" value="' . (int)$p['id'] . '" form="pbulk"> <b>' . h(IMP_REASONS[$p['reason']] ?? $p['reason']) . '</b>　' . h(imp_pend_label($p)) . '</label>'
      . '<p>' . h(trim(($raw['pref'] ?? '') . '　' . ($raw['brewery_ja'] ?: $raw['brewery'] ?? '') . '／' . ($raw['brand_ja'] ?: $raw['brand'] ?? '') . '／' . ($raw['name'] ?? '') . (($raw['ml'] ?? '') !== '' ? '　' . $raw['ml'] . 'ml' : '') . (($raw['jan'] ?? '') !== '' ? '　JAN ' . $raw['jan'] : ''))) . '</p><p class="muted">' . h($p['detail']) . '</p>'
      . '<form method="post" class="row">' . $csrf . '<input type="hidden" name="id" value="' . (int)$p['id'] . '"><input type="hidden" name="batch" value="' . $fb . '"><input type="hidden" name="reason" value="' . h($fr) . '"><input type="hidden" name="act" value="attach">' . $q1 . '</form>'
      . '<form method="post" class="row">' . $csrf . '<input type="hidden" name="id" value="' . (int)$p['id'] . '"><input type="hidden" name="batch" value="' . $fb . '"><input type="hidden" name="reason" value="' . h($fr) . '">'
      . '<input name="target" placeholder="改掛到：銘柄編號或酒款編號" maxlength="20" aria-label="改掛到"><button name="act" value="attach" class="sm">改掛既有</button>'
      . ($p['reason'] !== 'bad' ? '<button name="act" value="create" class="sm" data-confirm="確定這是新資料，新增' . ($p['bid'] === null ? '（連同缺的酒造／銘柄一起建）' : '') . '？">確認新增</button>' : '')
      . '<a class="sm" href="?p=pending&amp;edit=' . (int)$p['id'] . '">編輯後新增</a><input name="note" placeholder="略過原因（可留空）" maxlength="300" aria-label="略過原因"><button name="act" value="skip" class="sm">略過</button></form></div>';
  }
  page('匯入待處理（未處理 ' . $np . '）', $b);
}

// ---- 匯入批次紀錄 ----
function imp_batches_page(PDO $db, string $me): void {
  imp_ready($db);
  if (isset($_GET['id']) && ($b = imp_batch($db, (int)$_GET['id']))) {
    $rep = json_decode((string)$b['report'], true) ?: [];
    if (($_GET['csv'] ?? '') === '1') {
      $cls = ['new' => '新增', 'dup' => '重複跳過', 'pend' => '待處理'];
      $out = function () use ($rep, $cls) { foreach ($rep as $r) yield [$r[0], $cls[$r[1]] ?? $r[1], IMP_REASONS[$r[2]] ?? '', $r[5], $r[3], $r[4]]; };
      sake_csv_send('sakego-import-' . (int)$b['id'] . '.csv', ['列號', '結果', '待處理原因', '內容', '說明', '寫入／對到'], $out());
    }
    $np = $db->prepare("SELECT COUNT(*) FROM import_pending WHERE batch_id = ? AND status = 'pending'"); $np->execute([$b['id']]);
    $st = ['preview' => '預覽中（還沒寫入）', 'done' => '已寫入', 'cancel' => '已取消'];
    page('匯入批次 #' . (int)$b['id'], '<p class="tr-links"><a href="?p=imports">← 批次紀錄</a><a href="?p=imports&amp;id=' . (int)$b['id'] . '&amp;csv=1" download>⬇ 匯出這批報告（CSV）</a><a href="?p=pending&amp;batch=' . (int)$b['id'] . '">這批的待處理（' . (int)$np->fetchColumn() . '）</a><a href="?' . h(http_build_query(['p' => 'data', 'e' => 'sakes', 'batch' => imp_label($b)])) . '">這批新增的酒款</a></p>'
      . '<div class="card"><p>' . h($b['file']) . '・' . h($b['created_at']) . '・' . h($b['username']) . '・' . h($st[$b['status']] ?? $b['status']) . '・共 ' . (int)$b['n_rows'] . ' 列</p>' . imp_counts_html($b, $b['status'] === 'done') . '</div>' . imp_report_html($b, $rep));
  }
  $rows = $db->query('SELECT id, created_at, username, file, status, n_rows, n_new, n_dup, n_sus, n_pend, n_written FROM import_batches ORDER BY id DESC LIMIT 200')->fetchAll();
  $st = ['preview' => '預覽中', 'done' => '已寫入', 'cancel' => '已取消'];
  $b = '<p class="tr-links"><a href="?p=sakeimport">← 匯入酒款清單</a><a href="?p=pending">匯入待處理</a></p><table><tr><th>批次</th><th>時間</th><th>檔名</th><th>操作者</th><th>狀態</th><th>列數</th><th>新增</th><th>重複跳過</th><th>疑似重複</th><th>進待處理</th><th>實際寫入</th></tr>';
  foreach ($rows as $r) $b .= '<tr><td><a href="?p=imports&amp;id=' . (int)$r['id'] . '">#' . (int)$r['id'] . '</a></td><td>' . h($r['created_at']) . '</td><td>' . h($r['file']) . '</td><td>' . h($r['username']) . '</td><td>' . h($st[$r['status']] ?? $r['status']) . '</td><td>' . (int)$r['n_rows'] . '</td><td>' . (int)$r['n_new'] . '</td><td>' . (int)$r['n_dup'] . '</td><td>' . (int)$r['n_sus'] . '</td><td>' . (int)$r['n_pend'] . '</td><td>' . ($r['status'] === 'done' ? (int)$r['n_written'] : '—') . '</td></tr>';
  page('匯入批次紀錄', $b . '</table>' . ($rows ? '' : '<p class="muted">還沒有批次紀錄（這個功能上線前的匯入，可以用酒款列表的「匯入批次」篩選查）。</p>'));
}

// ---- 全庫重複檢查 ----
function dup_groups(PDO $db): array {
  $ign = array_flip($db->query('SELECT sig FROM dup_ignore')->fetchAll(PDO::FETCH_COLUMN)); $G = [];
  $add = function (string $kind, string $why, array $ids) use (&$G, $ign) { sort($ids); $ids = array_values(array_unique($ids)); if (count($ids) < 2) return; $sig = hash('sha256', $kind . ':' . implode(',', $ids)); if (isset($ign[$sig]) || isset($G[$sig])) return; $G[$sig] = ['kind' => $kind, 'why' => $why, 'ids' => $ids, 'sig' => $sig]; };
  $S = $db->query('SELECT id, brand_id, name, ml, jan FROM sakes')->fetchAll(); $byJ = []; $byK = [];
  foreach ($S as $s) { if ($s['jan'] !== '') $byJ[$s['jan']][] = $s['id']; $byK[$s['brand_id'] . '|' . sake_norm((string)$s['name']) . '|' . imp_ml($s['ml'])][] = $s['id']; }
  foreach ($byJ as $j => $l) $add('sake', '同 JAN（' . $j . '）', $l);
  foreach ($byK as $l) $add('sake', '同酒造＋銘柄＋酒款名＋容量', $l);
  $W = $db->query('SELECT id, area_id, name, zh FROM breweries WHERE seq IS NOT NULL AND merged_into IS NULL')->fetchAll(); $k = [];
  foreach ($W as $w) foreach (array_unique([sake_norm(id_key($w['name'])), sake_norm(id_key($w['zh']))]) as $n) if ($n !== '') $k[$w['area_id'] . '|' . $n][] = (int)$w['id'];
  foreach ($k as $l) $add('brewery', '同縣、酒造名正規化後相同（字形差異）', $l);
  $B = $db->query('SELECT id, brewery_id, name, zh FROM brands WHERE seq IS NOT NULL AND merged_into IS NULL')->fetchAll(); $k = [];
  foreach ($B as $x) foreach (array_unique([sake_norm($x['name']), sake_norm($x['zh'])]) as $n) if ($n !== '') $k[$x['brewery_id'] . '|' . $n][] = (int)$x['id'];
  foreach ($k as $l) $add('brand', '同酒造、銘柄名正規化後相同（字形差異）', $l);
  return array_values($G);
}
// 合併：酒款（保留一支，其他補空白欄位後刪除）；銘柄／酒造（只有自建的可以併進另一筆）
function dup_merge(PDO $db, string $kind, array $ids, string $keep, string $me): string {
  if (!in_array($keep, $ids, true)) return '請選要保留的那一筆';
  $others = array_values(array_diff($ids, [$keep])); $j = JSON_UNESCAPED_UNICODE;
  if ($kind === 'sake') {
    $q = $db->prepare('SELECT * FROM sakes WHERE id = ? FOR UPDATE'); $q->execute([$keep]); $k = $q->fetch(); if (!$k) return '酒款不存在';
    $gone = [];
    foreach ($others as $o) {
      $q->execute([$o]); $r = $q->fetch(); if (!$r) continue; $gone[] = $r;
      $set = []; $v = []; foreach (['name_ja', 'grade', 'polish', 'abv', 'ml', 'rice', 'smv', 'acidity', 'yeast', 'jan', 'summary', 'image', 'comment'] as $c) if (array_key_exists($c, $k) && ($k[$c] === null || (string)$k[$c] === '') && $r[$c] !== null && (string)$r[$c] !== '') { $set[] = "`$c` = ?"; $v[] = $r[$c]; $k[$c] = $r[$c]; }
      if ($set) { $v[] = $keep; $db->prepare('UPDATE sakes SET ' . implode(', ', $set) . ' WHERE id = ?')->execute($v); }
      try { $db->prepare('UPDATE photo_subs SET sake_id = ? WHERE sake_id = ?')->execute([$keep, $o]); } catch (PDOException $e) { }
      $db->prepare('DELETE FROM sakes WHERE id = ?')->execute([$o]);
    }
    audit_any($db, $me, '全庫重複檢查：合併酒款', 'sakes:' . $keep, ['刪除' => $gone], ['保留' => $keep]);
    return '';
  }
  $t = $kind === 'brand' ? 'brands' : 'breweries'; $q = $db->prepare("SELECT * FROM `$t` WHERE id = ? FOR UPDATE"); $rows = [];
  foreach ($ids as $i) { $q->execute([(int)$i]); if ($r = $q->fetch()) $rows[(int)$i] = $r; }
  foreach ($others as $o) if ($rows[(int)$o]['sakenowa_id'] !== null) return '編號 ' . $o . ' 是 Sakenowa 收錄的' . ($kind === 'brand' ? '銘柄' : '酒造') . '，不能併進別筆（可以選它當保留的那筆，或標記為不同）';
  foreach ($others as $o) {
    if ($kind === 'brand') { $db->prepare('UPDATE sakes SET brand_id = ? WHERE brand_id = ?')->execute([(int)$keep, (int)$o]); $db->prepare('UPDATE IGNORE shop_brands SET brand_id = ? WHERE brand_id = ?')->execute([(int)$keep, (int)$o]); }
    else $db->prepare('UPDATE brands SET brewery_id = ? WHERE brewery_id = ?')->execute([(int)$keep, (int)$o]);
    $db->prepare("UPDATE `$t` SET source = 'merged', merged_into = ?, seq = NULL WHERE id = ?")->execute([(int)$keep, (int)$o]);
    $db->prepare("INSERT INTO id_links (kind, own_id, sakenowa_id, action, username, note) VALUES (?,?,NULL,'merge',?,?)")->execute([$kind, (int)$o, $me, '併入 ' . $keep]);
  }
  audit_any($db, $me, '全庫重複檢查：合併' . ($kind === 'brand' ? '銘柄' : '酒造'), $t . ':' . $keep, ['併入' => $others], ['保留' => $keep]);
  return '';
}
function dupscan_page(PDO $db, string $me, string $csrf, bool $isPost): void {
  imp_ready($db);
  if ($isPost) {
    $kind = post('kind', 10); if (!in_array($kind, ['sake', 'brand', 'brewery'], true)) go('p=dupscan', '不明的種類。');
    $ids = array_values(array_filter(array_map('trim', explode(',', post('ids', 300))), 'strlen')); sort($ids);
    $db->beginTransaction();
    try {
      if (post('do') === 'dup_ignore') { $db->prepare('INSERT IGNORE INTO dup_ignore (sig, kind, ids, username) VALUES (?,?,?,?)')->execute([hash('sha256', $kind . ':' . implode(',', $ids)), $kind, implode(',', $ids), $me]); audit_any($db, $me, '全庫重複檢查：標記為不同', $kind . ':' . implode(',', $ids), null, null); $e = ''; }
      else $e = dup_merge($db, $kind, $ids, post('keep', 20), $me);
      if ($e !== '') { $db->rollBack(); go('p=dupscan&run=1', '沒有變更：' . $e . '。'); }
      $db->commit();
    } catch (Throwable $x) { if ($db->inTransaction()) $db->rollBack(); go('p=dupscan&run=1', '沒有變更：資料庫發生錯誤。'); }
    go('p=dupscan&run=1', '已完成。');
  }
  $b = '<p class="tr-links"><a href="?p=data&amp;e=sakes">← 回酒款</a><a href="?p=sakeimport">匯入酒款清單</a><a href="?p=pending">匯入待處理</a></p>'
    . '<div class="card"><p>用和匯入相同的比對鍵與正規化掃全庫，列出疑似重複群組：同 JAN 不同名、同酒造＋銘柄＋酒款名＋容量多筆、同縣字形差異的酒造、同酒造字形差異的銘柄。每組可以合併或標記為不同（標記後不再列出）。</p><form method="get"><input type="hidden" name="p" value="dupscan"><input type="hidden" name="run" value="1"><button class="ok">開始檢查</button></form></div>';
  if (($_GET['run'] ?? '') !== '1') page('全庫重複檢查', $b);
  $G = dup_groups($db); $kn = ['sake' => '酒款', 'brand' => '銘柄', 'brewery' => '酒造'];
  $cnt = ['sake' => 0, 'brand' => 0, 'brewery' => 0]; foreach ($G as $g) $cnt[$g['kind']]++;
  $b .= '<p class="tr-sum"><span>疑似重複群組 <b>' . count($G) . '</b></span><span>酒款 <b>' . $cnt['sake'] . '</b></span><span>銘柄 <b>' . $cnt['brand'] . '</b></span><span>酒造 <b>' . $cnt['brewery'] . '</b></span></p>';
  if (!$G) page('全庫重複檢查', $b . '<p class="msg">檢查完成：0 組疑似重複。</p>');
  foreach (array_slice($G, 0, 300) as $g) {
    $o = '';
    foreach ($g['ids'] as $i) {
      if ($g['kind'] === 'sake') { $q = $db->prepare('SELECT s.id, s.name, s.ml, s.jan, s.status, b.zh bz, w.zh wz FROM sakes s LEFT JOIN brands b ON b.id = s.brand_id LEFT JOIN breweries w ON w.id = b.brewery_id WHERE s.id = ?'); $q->execute([$i]); $r = $q->fetch(); $t = $r ? $r['wz'] . '／' . $r['bz'] . '／' . $r['name'] . ($r['ml'] ? ' ' . $r['ml'] . 'ml' : '') . ($r['jan'] ? '／JAN ' . $r['jan'] : '') . '（' . ($r['status'] === 'live' ? '已上線' : '草稿') . '）' : ''; $lk = '/manage/?p=data&e=sakes&id=' . $i; }
      elseif ($g['kind'] === 'brand') { $q = $db->prepare('SELECT b.zh, b.name, b.sakenowa_id, w.zh wz, (SELECT COUNT(*) FROM sakes s WHERE s.brand_id = b.id) n FROM brands b JOIN breweries w ON w.id = b.brewery_id WHERE b.id = ?'); $q->execute([(int)$i]); $r = $q->fetch(); $t = $r ? $r['wz'] . '／' . $r['zh'] . '（' . $r['name'] . '）・' . ($r['sakenowa_id'] !== null ? 'Sakenowa ' . $r['sakenowa_id'] : '自建') . '・酒款 ' . $r['n'] : ''; $lk = '/brand/' . $i . '/'; }
      else { $q = $db->prepare('SELECT w.zh, w.name, w.sakenowa_id, a.zh az, (SELECT COUNT(*) FROM brands b WHERE b.brewery_id = w.id AND b.merged_into IS NULL) n FROM breweries w JOIN areas a ON a.id = w.area_id WHERE w.id = ?'); $q->execute([(int)$i]); $r = $q->fetch(); $t = $r ? $r['zh'] . '（' . $r['name'] . '）・' . $r['az'] . '・' . ($r['sakenowa_id'] !== null ? 'Sakenowa ' . $r['sakenowa_id'] : '自建') . '・銘柄 ' . $r['n'] : ''; $lk = '/brewery/' . $i . '/'; }
      $o .= '<label class="ck"><input type="radio" name="keep" value="' . h((string)$i) . '"> 保留 <a href="' . h($lk) . '" target="_blank">' . h((string)$i) . '</a>　' . h($t) . '</label>';
    }
    $b .= '<form method="post" class="card">' . $csrf . '<input type="hidden" name="kind" value="' . $g['kind'] . '"><input type="hidden" name="ids" value="' . h(implode(',', $g['ids'])) . '"><h3>' . $kn[$g['kind']] . '：' . h($g['why']) . '</h3>' . $o
      . '<div class="row"><button name="do" value="dup_merge" class="ok" data-confirm="確定合併？沒有選中的' . $kn[$g['kind']] . '會併進保留的那一筆' . ($g['kind'] === 'sake' ? '（補空白欄位後刪除）' : '') . '。">合併到選中的那筆</button><button name="do" value="dup_ignore">標記為不同</button></div></form>';
  }
  page('全庫重複檢查', $b);
}
