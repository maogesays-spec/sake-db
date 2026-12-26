<?php
// 聯絡訊息收件匣。預設只顯示隱碼；輸入驗證碼才顯示完整內容，而且只在那一次畫面有效
declare(strict_types=1);
require_once dirname(__DIR__) . '/inc/inbox.php';

const REVEAL_SECONDS = 300;
const MSG_EXPIRED = 'at < NOW() - INTERVAL 1 YEAR';

function msg_audit(PDO $db, string $me, string $action, string $target, $before = null, $after = null): void {
  $j = function ($v) { return $v === null ? null : json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); };
  $db->prepare('INSERT INTO audit_log (username, action, target, before_json, after_json) VALUES (?,?,?,?,?)')->execute([$me, $action, $target, $j($before), $j($after)]);
}
function msg_row(PDO $db, int $id): ?array { $q = $db->prepare('SELECT * FROM messages WHERE id = ?'); $q->execute([$id]); return $q->fetch() ?: null; }
function msg_topic(string $t): string { return MSG_TOPICS[$t][0] ?? $t; }
function msg_reach(array $d, bool $full): string {
  $o = []; if (($d['email'] ?? '') !== '') $o[] = $full ? $d['email'] : mask_email($d['email']); if (($d['line'] ?? '') !== '') $o[] = 'LINE：' . ($full ? $d['line'] : mask_id($d['line']));
  return implode('／', $o);
}
function msg_preview(array $d): string { return $d ? mask_text((string)($d['body'] ?? ''), [$d['name'] ?? '', $d['email'] ?? '', $d['line'] ?? '']) : '（打不開，請檢查 data_key）'; }
// 驗證碼：只收手機上的 6 位數字，不消耗備援碼。成功回空字串
function msg_otp(PDO $db, string $me): string {
  $c = (string)preg_replace('/\s+/', '', post('code', 12));
  if (!preg_match('/^\d{6}$/', $c)) return '請輸入手機 App 上的 6 位數字。';
  try { [$ok, $e] = otp_check($db, $me, $c); } catch (Throwable $x) { return '驗證碼資料打不開，設定檔的 data_key 可能和原本的不同。'; }
  return $ok ? '' : $e;
}
function csv_cell(string $s): string { if (preg_match('/^[\s]*[=+\-@\t\r]/u', $s)) $s = "'" . $s; return '"' . str_replace('"', '""', $s) . '"'; } // 防止試算表把內容當公式執行

function inbox_page(PDO $db, string $me, string $csrf, bool $isPost): void {
  if (empty($_SESSION['otp'])) page('聯絡訊息', '<p class="msg bad">要先啟用手機驗證碼，才能看聯絡訊息。<a href="/manage/?p=security">現在設定</a></p>');
  $db->exec(MSG_SQL); rate_clean($db);
  // 篩選條件只取自下面的清單
  $S = ['new' => "status = 'new'", 'replied' => "status = 'replied'", 'done' => "status = 'done'", 'spam' => "status = 'spam'", 'all' => "status <> 'spam'"];
  $K = ['' => '1=1', 'contact' => "kind = 'contact'", 'ad' => "kind = 'ad'", 'shop' => "kind = 'shop'"];
  $s = 'new'; foreach (array_keys($S) as $x) if ($x === ($_GET['s'] ?? null)) $s = $x;
  $k = ''; foreach (array_keys($K) as $x) if ($x === ($_GET['k'] ?? null)) $k = $x;
  $list = 'p=inbox&s=' . $s . ($k !== '' ? '&k=' . $k : ''); $where = $S[$s] . ' AND ' . $K[$k];
  $do = $isPost ? post('do') : ''; $id = (int)($_GET['m'] ?? 0); $here = $id ? 'p=inbox&m=' . $id : $list;

  if (strpos($do, 'st_') === 0 && isset(MSG_STATUS[substr($do, 3)])) {
    $to = substr($do, 3); $ids = array_slice(array_unique(array_filter(array_map('intval', (array)($_POST['ids'] ?? [])))), 0, 200); $n = 0;
    if (!$ids) go($here, '請先勾選訊息。');
    $db->beginTransaction();
    try {
      foreach ($ids as $i) {
        $r = msg_row($db, $i); if (!$r || $r['status'] === $to) continue;
        $db->prepare('UPDATE messages SET status = ?, handled_by = ?, handled_at = NOW() WHERE id = ?')->execute([$to, $me, $i]);
        msg_audit($db, $me, '訊息：' . MSG_STATUS[$to], 'msg:' . $i, ['status' => $r['status']], ['status' => $to]); $n++;
      }
      $db->commit();
    } catch (Throwable $e) { $db->rollBack(); go($here, '沒有儲存：資料庫發生錯誤。'); }
    go($here, "已將 {$n} 筆設為「" . MSG_STATUS[$to] . '」。');
  }
  if ($do === 'notify') {
    $m = post('email', 120); if ($m !== '' && !filter_var($m, FILTER_VALIDATE_EMAIL)) go($list, '沒有儲存：Email 格式不正確。');
    $db->exec(SETTINGS_SQL); $db->prepare("INSERT INTO settings (k, v) VALUES ('notify_email', ?) ON DUPLICATE KEY UPDATE v = VALUES(v)")->execute([$m]);
    msg_audit($db, $me, $m === '' ? '關閉通知信' : '修改通知信箱', 'inbox'); go($list, $m === '' ? '已關閉通知信。' : '已儲存通知信箱。');
  }
  if ($do === 'purge') {
    if (!isset($_POST['sure'])) go($list, '沒有刪除：請先勾選確認。');
    $db->beginTransaction();
    try { $ids = $db->query('SELECT id FROM messages WHERE ' . MSG_EXPIRED . ' FOR UPDATE')->fetchAll(PDO::FETCH_COLUMN); $q = $db->prepare('DELETE FROM messages WHERE id = ?'); foreach ($ids as $i) $q->execute([$i]); msg_audit($db, $me, '刪除到期訊息', 'inbox', ['ids' => implode(',', $ids)], ['count' => count($ids)]); $db->commit(); }
    catch (Throwable $e) { $db->rollBack(); go($list, '沒有刪除：資料庫發生錯誤。'); }
    go($list, '已刪除 ' . count($ids) . ' 筆到期訊息。');
  }
  if ($do === 'csv_mask' || $do === 'csv_full') {
    $full = $do === 'csv_full'; if ($full && ($e = msg_otp($db, $me)) !== '') go($list, '沒有匯出：' . $e);
    $o = "\xEF\xBB\xBF" . implode(',', array_map('csv_cell', ['編號', '收到時間', '種類', '主旨', '姓名', '聯絡方式', '內容', '狀態', '來源頁', '驗證'])) . "\r\n"; $ids = [];
    foreach ($db->query('SELECT * FROM messages WHERE ' . $where . ' ORDER BY id DESC LIMIT 5000') as $r) {
      $d = msg_data($r); $ids[] = $r['id'];
      $o .= implode(',', array_map('csv_cell', [(string)$r['id'], $r['at'], MSG_KINDS[$r['kind']] ?? $r['kind'], msg_topic($r['topic']), $full ? (string)($d['name'] ?? '') : mask_name((string)($d['name'] ?? '')), msg_reach($d, $full), $full ? (string)($d['body'] ?? '') : msg_preview($d), MSG_STATUS[$r['status']] ?? $r['status'], $r['source_page'], MSG_CHECKED[$r['checked']] ?? ''])) . "\r\n";
    }
    msg_audit($db, $me, $full ? '匯出完整個資' : '匯出隱碼版', 'inbox', null, ['count' => count($ids), 'ids' => implode(',', $ids)]);
    header('Content-Type: text/csv; charset=utf-8'); header('Content-Disposition: attachment; filename="sakego-messages-' . ($full ? 'full-' : 'masked-') . gmdate('Ymd-His', time() + 8 * 3600) . '.csv"'); echo $o; exit;
  }
  if ($id) msg_detail($db, $me, $csrf, $id, $do);
  if ($isPost) go($list, '沒有這個動作。');

  // ---- 列表 ----
  $b = '<div class="tabs">';
  foreach (MSG_STATUS + ['all' => '全部（不含垃圾）'] as $x => $l) $b .= '<a href="?p=inbox&amp;s=' . $x . ($k !== '' ? '&amp;k=' . $k : '') . '"' . ($x === $s ? ' class="on"' : '') . '>' . h($l) . ' ' . (int)$db->query('SELECT COUNT(*) FROM messages WHERE ' . $S[$x] . ' AND ' . $K[$k])->fetchColumn() . '</a>';
  $b .= '</div><div class="tabs small">';
  foreach (['' => '全部種類'] + MSG_KINDS as $x => $l) $b .= '<a href="?p=inbox&amp;s=' . $s . ($x !== '' ? '&amp;k=' . $x : '') . '"' . ($x === $k ? ' class="on"' : '') . '>' . h($l) . '</a>';
  $b .= '</div><form method="post" id="list" data-unit="筆">' . $csrf . '<div class="bar sticky"><label class="c"><input type="checkbox" id="all"> 全選</label><span id="n">已選 0 筆</span>';
  foreach (['replied' => 'ok', 'done' => 'ok', 'spam' => 'no', 'new' => ''] as $x => $c) $b .= '<button name="do" value="st_' . $x . '" class="' . $c . '">' . h(MSG_STATUS[$x]) . '</button>';
  $b .= '</div><table><tr><th><th>收到時間<th>種類・主旨<th>姓名<th>聯絡方式<th>內容<th>狀態<th>來源頁</tr>';
  $total = (int)$db->query('SELECT COUNT(*) FROM messages WHERE ' . $where)->fetchColumn(); $pg = max(1, min((int)ceil($total / 50) ?: 1, (int)($_GET['pg'] ?? 1)));
  $q = $db->prepare('SELECT * FROM messages WHERE ' . $where . ' ORDER BY id DESC LIMIT 50 OFFSET ?'); $q->bindValue(1, ($pg - 1) * 50, PDO::PARAM_INT); $q->execute();
  foreach ($q as $r) {
    $d = msg_data($r);
    $b .= '<tr><td><input type="checkbox" name="ids[]" value="' . (int)$r['id'] . '" aria-label="選取第 ' . (int)$r['id'] . ' 筆"><td class="nw">' . h(substr($r['at'], 0, 16)) . '<td>' . h(MSG_KINDS[$r['kind']] ?? $r['kind']) . '<br><small>' . h(msg_topic($r['topic'])) . '</small><td>' . h(mask_name((string)($d['name'] ?? ''))) . '<td>' . h(msg_reach($d, false)) . '<td><a href="?p=inbox&amp;m=' . (int)$r['id'] . '">' . h(msg_preview($d)) . '</a><td>' . h(MSG_STATUS[$r['status']] ?? $r['status']) . ($r['checked'] === 'down' ? '<br><span class="tag">未驗證</span>' : '') . '<td>' . h($r['source_page']) . '</tr>';
  }
  $b .= '</table></form>' . ($total ? '' : '<p>這個分類沒有訊息。</p>');
  if ($total > 50) { $b .= '<p>'; for ($i = 1; $i <= ceil($total / 50); $i++) $b .= $i === $pg ? ' <b>' . $i . '</b>' : ' <a href="?' . h($list) . '&amp;pg=' . $i . '">' . $i . '</a>'; $b .= '</p>'; }
  $old = (int)$db->query('SELECT COUNT(*) FROM messages WHERE ' . MSG_EXPIRED)->fetchColumn();
  $b .= '<form method="post" class="card">' . $csrf . '<h2>匯出 CSV</h2><p>匯出目前篩選的 ' . $total . ' 筆。完整版含個資，要輸入驗證碼，並會留下紀錄。</p><button name="do" value="csv_mask">匯出隱碼版</button><label>驗證碼<input name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="8"></label><button name="do" value="csv_full" class="no">匯出完整版</button></form>'
    . '<form method="post" class="card">' . $csrf . '<h2>新訊息通知</h2><p>有新訊息時寄信提醒，信裡不含任何個資。留空就不寄。</p><label>通知信箱<input type="email" name="email" value="' . h(notify_email($db)) . '" maxlength="120"></label><button name="do" value="notify" class="ok">儲存</button></form>'
    . '<form method="post" class="card">' . $csrf . '<h2>刪除到期資料</h2><p>訊息保留 1 年。目前到期：' . $old . ' 筆。</p>' . ($old ? '<label class="c"><input type="checkbox" name="sure"> 我知道刪除後無法復原</label><button name="do" value="purge" class="no">刪除 ' . $old . ' 筆</button>' : '') . '</form>';
  if (!form_ready()) $b = '<p class="msg bad">前台表單還沒開放：設定檔要有 recaptcha_site_key 和 recaptcha_secret。開放之前，聯絡頁會請訪客改用 Email。</p>' . $b;
  page('聯絡訊息', $b);
}

function msg_detail(PDO $db, string $me, string $csrf, int $id, string $do): void {
  $r = msg_row($db, $id); if (!$r) fail('找不到這筆訊息。', 404);
  $here = 'p=inbox&m=' . $id; $full = false; $e = '';
  if ($do === 'msg_note') {
    $n = post('note', 1000); $db->prepare('UPDATE messages SET note_enc = ? WHERE id = ?')->execute([$n === '' ? null : enc($n, 'note:' . $r['uid']), $id]);
    msg_audit($db, $me, '修改訊息備註', 'msg:' . $id); go($here, '已儲存備註。');
  }
  if ($do === 'msg_delete') {
    if (!isset($_POST['sure'])) go($here, '沒有刪除：請先勾選確認。');
    $db->beginTransaction();
    try { $db->prepare('DELETE FROM messages WHERE id = ?')->execute([$id]); msg_audit($db, $me, '刪除訊息', 'msg:' . $id); $db->commit(); } catch (Throwable $x) { $db->rollBack(); go($here, '沒有刪除：資料庫發生錯誤。'); }
    go('p=inbox', '已刪除第 ' . $id . ' 筆訊息。');
  }
  if ($do === 'reveal') { $e = msg_otp($db, $me); if ($e === '') { msg_audit($db, $me, '查看完整個資', 'msg:' . $id); $full = true; header('Refresh: ' . REVEAL_SECONDS . '; url=/manage/?' . $here); } }
  elseif ($do !== '') go($here, '沒有這個動作。');

  $d = msg_data($r); $row = function (string $l, string $v, string $copy = ''): string { return '<tr><th>' . h($l) . '<td>' . $v . ($copy !== '' ? ' <button type="button" data-copy="' . h($copy) . '">複製</button>' : '') . '</tr>'; };
  $v = function (string $k, callable $mask) use ($d, $full): string { $x = (string)($d[$k] ?? ''); return h($full ? $x : $mask($x)); };
  $c = function (string $k) use ($d, $full): string { return $full ? (string)($d[$k] ?? '') : ''; };
  $b = '<p><a href="?p=inbox">← 回列表</a></p>' . ($e !== '' ? '<p class="msg bad">' . h($e) . '</p>' : '') . ($full ? '<p class="msg" data-reveal>已顯示完整資料。離開這頁或 5 分鐘後會自動隱藏。</p>' : '')
    . '<table class="kv">' . $row('收到時間', h($r['at'])) . $row('種類', h(MSG_KINDS[$r['kind']] ?? $r['kind'])) . $row('主旨', h(msg_topic($r['topic']))) . $row('狀態', h(MSG_STATUS[$r['status']] ?? $r['status']) . ($r['handled_by'] !== '' ? '（' . h($r['handled_by']) . ' 於 ' . h($r['handled_at']) . '）' : ''))
    . $row('來源頁', $r['source_page'] !== '' ? '<a href="' . h($r['source_page']) . '" target="_blank" rel="noopener noreferrer">' . h($r['source_page']) . '</a>' : '沒有紀錄') . $row('安全驗證', h((MSG_CHECKED[$r['checked']] ?? '') . ($r['score'] !== null ? '（' . $r['score'] . ' 分，滿分 1）' : '')))
    . $row('姓名', $v('name', 'mask_name')) . $row('Email', $v('email', 'mask_email'), $c('email')) . $row('LINE ID', $v('line', 'mask_id'), $c('line')) . $row('內容', $full ? '<div class="pre">' . h($d['body'] ?? '') . '</div>' : h(msg_preview($d))) . '</table>';
  if (!$full) $b .= '<form method="post" class="card">' . $csrf . '<h2>顯示完整資料</h2><p>需要聯絡對方時才打開，每次查看都會留下紀錄。</p><label>手機 App 上的 6 位數字<input name="code" required inputmode="numeric" autocomplete="one-time-code" maxlength="8"></label><button name="do" value="reveal" class="ok">顯示完整資料</button></form>';
  $b .= '<form method="post" class="bar">' . $csrf . '<input type="hidden" name="ids[]" value="' . $id . '"><span>改狀態：</span>'; foreach (MSG_STATUS as $x => $l) if ($x !== $r['status']) $b .= '<button name="do" value="st_' . $x . '"' . ($x === 'spam' ? ' class="no"' : '') . '>' . h($l) . '</button>';
  $b .= '</form><form method="post" class="card">' . $csrf . '<label>內部備註（請不要寫對方的電話或 Email）<textarea name="note" rows="3" maxlength="1000">' . h(msg_note($r)) . '</textarea></label><button name="do" value="msg_note" class="ok">儲存備註</button></form>'
    . '<form method="post" class="card">' . $csrf . '<h2>刪除這筆訊息</h2><p>對方要求刪除個資時使用。</p><label class="c"><input type="checkbox" name="sure"> 我知道刪除後無法復原</label><button name="do" value="msg_delete" class="no">刪除</button></form>';
  page('訊息 #' . $id, $b);
}
