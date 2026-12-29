<?php
// LINE「問毛哥」AI 問答：開關、上限、自動降級提示、用量、指定配對、最近問答（只有登入後台的人看得到）
declare(strict_types=1);
require_once dirname(__DIR__) . '/inc/ask.php';
require_once __DIR__ . '/data.php'; // setting_save、audit_any、brand_exists

function ask_brand_name(PDO $db, int $id): string {
  $q = $db->prepare('SELECT b.zh, b.name, w.zh wz FROM brands b LEFT JOIN breweries w ON w.id = b.brewery_id WHERE b.id = ? AND b.seq IS NOT NULL'); $q->execute([$id]); $r = $q->fetch();
  return $r ? ($r['zh'] !== '' ? $r['zh'] : $r['name']) . ($r['wz'] ? '（' . $r['wz'] . '）' : '') : '';
}
// 指定配對表單的欄位檢查；有錯就帶訊息回到頁面
function ask_pin_input(PDO $db): array {
  $keys = ask_keys(post('pin_keys', 300)); $bid = post('pin_brand', 12); $note = trim(post('pin_note', 200)); $exp = post('pin_expires', 10);
  if (!$keys) go('p=ask#pins', '沒有儲存：請填觸發關鍵字（多個用逗號隔開）。');
  if (!preg_match('/^\d{1,9}$/', $bid) || !brand_exists($db, (int)$bid)) go('p=ask#pins', '沒有儲存：找不到這個銘柄編號（可以到網站銘柄頁網址看編號，例如 /brand/6/ 的 6）。');
  if ($exp !== '' && (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $exp) || !strtotime($exp))) go('p=ask#pins', '沒有儲存：到期日格式要是 2027-03-31。');
  return ['keywords' => implode(',', $keys), 'brand_id' => (int)$bid, 'note' => mb_substr($note, 0, 200, 'UTF-8'), 'coop' => isset($_POST['pin_coop']) ? 1 : 0, 'enabled' => isset($_POST['pin_on']) ? 1 : 0, 'expires' => $exp === '' ? null : $exp];
}
function ask_page(PDO $db, string $me, string $csrf, bool $isPost): void {
  ask_tables($db);
  if ($isPost) {
    $do = post('do'); $id = (int)post('id', 12);
    if ($do === 'ask_save') {
      $before = ask_settings($db); $per = post('ask_per', 10); $mon = post('ask_monthly', 10); $bud = post('ask_budget', 10); $m = post('ask_model', 50);
      if (!preg_match('/^\d{1,3}$/', $per) || (int)$per < 1 || (int)$per > 200) go('p=ask', '沒有儲存：每人每日上限要在 1～200 之間。');
      if (!preg_match('/^\d{1,6}$/', $mon) || (int)$mon < 1 || (int)$mon > 100000) go('p=ask', '沒有儲存：全站每月上限要在 1～100000 之間。');
      if (!preg_match('/^\d{1,6}$/', $bud) || (int)$bud < 1 || (int)$bud > 100000) go('p=ask', '沒有儲存：每月費用上限要在 NT$1～100000 之間。');
      if (!isset(ASK_MODELS[$m])) go('p=ask', '沒有儲存：模型選項不正確。');
      // 重新儲存＝管理員確認過，解除自動降級
      $after = ['on' => isset($_POST['ask_on']), 'perUser' => (int)$per, 'monthly' => (int)$mon, 'budget' => (int)$bud, 'model' => $m, 'tripped' => '', 'trippedAt' => ''];
      try { setting_save($db, $me, 'ask_ai', '修改問毛哥 AI 設定', $before, $after); }
      catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); go('p=ask', '沒有儲存：資料庫發生錯誤。'); }
      go('p=ask', '已儲存問毛哥 AI 設定，立即生效。');
    }
    if ($do === 'pin_add') {
      $v = ask_pin_input($db);
      $db->prepare('INSERT INTO ask_pins (keywords, brand_id, note, coop, enabled, expires) VALUES (?, ?, ?, ?, ?, ?)')->execute([$v['keywords'], $v['brand_id'], $v['note'], $v['coop'], $v['enabled'], $v['expires']]);
      audit_any($db, $me, '新增指定配對', 'ask_pins:' . $db->lastInsertId(), null, $v);
      go('p=ask#pins', '已新增指定配對。');
    }
    if (($do === 'pin_save' || $do === 'pin_del') && $id > 0) {
      $q = $db->prepare('SELECT keywords, brand_id, note, coop, enabled, expires FROM ask_pins WHERE id = ?'); $q->execute([$id]); $old = $q->fetch(PDO::FETCH_ASSOC);
      if (!$old) go('p=ask#pins', '找不到這條指定配對。');
      if ($do === 'pin_del') { $db->prepare('DELETE FROM ask_pins WHERE id = ?')->execute([$id]); audit_any($db, $me, '刪除指定配對', 'ask_pins:' . $id, $old, null); go('p=ask#pins', '已刪除指定配對。'); }
      $v = ask_pin_input($db);
      $db->prepare('UPDATE ask_pins SET keywords = ?, brand_id = ?, note = ?, coop = ?, enabled = ?, expires = ? WHERE id = ?')->execute([$v['keywords'], $v['brand_id'], $v['note'], $v['coop'], $v['enabled'], $v['expires'], $id]);
      audit_any($db, $me, '修改指定配對', 'ask_pins:' . $id, $old, $v);
      go('p=ask#pins', '已儲存指定配對。');
    }
    go('p=ask', '沒有這個動作。');
  }

  $s = ask_settings($db); $r = ask_ready($db); $m = ask_month($db);
  $st = $r['ok'] ? '<p class="msg">運作中：LINE 一對一聊天的自由問句由 AI 回答；精確關鍵字（排名、條碼、酒名…）照舊直接回覆，不花 AI 費用。</p>'
    : ($s['tripped'] !== '' ? '<p class="msg bad">' . h(ask_trip_text($s['tripped'])) . '（' . h($s['trippedAt']) . '）。調高上限或確認後按「儲存」就會恢復 AI。</p>'
    : '<p class="msg bad">目前沒有運作：' . h($r['why']) . '。LINE 照舊用關鍵字回覆。</p>');
  $q = $db->query("SELECT COUNT(DISTINCT who) FROM ask_log WHERE route = 'limit' AND at >= CURDATE()"); $hitUsers = (int)$q->fetchColumn();
  if ($hitUsers > 0 && $s['tripped'] === '') $st .= '<p class="msg bad">今天有 ' . $hitUsers . ' 位使用者達到每人每日上限，他們今天改用關鍵字回覆。</p>';
  $opt = ''; foreach (ASK_MODELS as $k => $l) $opt .= '<option value="' . h($k) . '"' . ($s['model'] === $k ? ' selected' : '') . '>' . h($l) . '</option>';
  $kwRatio = $m['n'] > 0 ? round($m['kw'] / $m['n'] * 100) : 0;
  $b = '<form method="post" class="card">' . $csrf . '<h2>開關與上限</h2>' . $st
    . '<label class="c"><input type="checkbox" name="ask_on"' . ($s['on'] ? ' checked' : '') . '> 開放問毛哥 AI（關閉時 LINE 全部走關鍵字回覆，跟以前一樣，不呼叫 AI、不記錄問題）</label>'
    . '<label>每人每日 AI 問答上限（次；1～200，到了當天改用關鍵字回覆）<input name="ask_per" inputmode="numeric" value="' . $s['perUser'] . '"></label>'
    . '<label>全站每月 AI 問答上限（次；1～100000）<input name="ask_monthly" inputmode="numeric" value="' . $s['monthly'] . '"></label>'
    . '<label>每月 AI 費用上限（新台幣，依 API 用量估算；1～100000）<input name="ask_budget" inputmode="numeric" value="' . $s['budget'] . '"></label>'
    . '<label>模型<select name="ask_model">' . $opt . '</select></label>'
    . '<p>全站每月次數或費用一到，系統會自動切回關鍵字回覆，並在這裡顯示提示；調高上限或確認後按「儲存」才會恢復。</p>'
    . '<button name="do" value="ask_save" class="ok">儲存</button></form>';
  $b .= '<section class="card"><h2>本月用量</h2><table><tr><th>問答總數</th><th>AI 回答</th><th>關鍵字直回</th><th>超過上限或 AI 失敗（改用關鍵字）</th><th>估算費用</th></tr>'
    . '<tr><td>' . $m['n'] . '</td><td>' . $m['ai'] . ' ／上限 ' . $s['monthly'] . '</td><td>' . $m['kw'] . '（' . $kwRatio . '%）</td><td>' . $m['fb'] . '</td><td>NT$' . number_format($m['cost'], 2) . ' ／上限 NT$' . $s['budget'] . '</td></tr></table>'
    . '<p>費用是依 API 回報的用量乘上牌價估算（美元以 ' . ASK_TWD . ' 換算），實際金額以 Anthropic 帳單為準。拍酒標辨識的用量另外在「網站設定」顯示。</p></section>';

  // 指定配對
  $rows = '';
  foreach ($db->query('SELECT * FROM ask_pins ORDER BY enabled DESC, id DESC') as $p) {
    $expired = $p['expires'] !== null && $p['expires'] < date('Y-m-d');
    $rows .= '<form method="post" class="card">' . $csrf . '<input type="hidden" name="id" value="' . (int)$p['id'] . '">'
      . '<p><b>#' . (int)$p['id'] . '</b> ' . h(ask_brand_name($db, (int)$p['brand_id']) ?: '（找不到銘柄）') . ($p['coop'] ? ' <span class="badge">合作</span>' : '') . (!$p['enabled'] ? ' <span class="muted">停用中</span>' : '') . ($expired ? ' <span class="muted">已到期</span>' : '') . '</p>'
      . ask_pin_fields($p) . '<button name="do" value="pin_save" class="ok">儲存</button> <button name="do" value="pin_del" onclick="return confirm(\'確定刪除這條指定配對？\')">刪除</button></form>';
  }
  $b .= '<section id="pins"><h2>指定配對（優先於 AI）</h2><p>問題裡有包含觸發關鍵字，就以指定銘柄為主推薦：AI 開著時由 AI 用這支酒的資料說明理由（可以順帶提一支備選，但主推不換）；AI 沒開或超過上限時，用固定格式回覆。勾「合作」的回覆會自動加上「合作推薦」標示（店家或品牌付費合作必須勾）。</p>'
    . '<form method="post" class="card">' . $csrf . '<h3>新增</h3>' . ask_pin_fields(['keywords' => '', 'brand_id' => '', 'note' => '', 'coop' => 0, 'enabled' => 1, 'expires' => null]) . '<button name="do" value="pin_add" class="ok">新增指定配對</button></form>'
    . ($rows !== '' ? $rows : '<p class="muted">還沒有指定配對。</p>') . '</section>';

  // 最近問答（品質抽查）
  $list = '';
  foreach ($db->query('SELECT at, route, question, answer_len, cost, pin_id FROM ask_log ORDER BY id DESC LIMIT 50') as $x) {
    $list .= '<tr><td>' . h(substr((string)$x['at'], 5, 11)) . '</td><td>' . h(ASK_ROUTES[$x['route']] ?? $x['route']) . ($x['pin_id'] !== null ? '・配對 #' . (int)$x['pin_id'] : '') . '</td><td>' . h($x['question']) . '</td><td>' . (int)$x['answer_len'] . '</td><td>' . ((float)$x['cost'] > 0 ? 'NT$' . number_format((float)$x['cost'], 3) : '—') . '</td></tr>';
  }
  $b .= '<section class="card"><h2>最近 50 則問答</h2><p>只在開關打開時記錄。使用者只存雜湊（看不出是誰），問題原文保存 ' . ASK_KEEP_DAYS . ' 天後自動刪除。</p>'
    . ($list !== '' ? '<table><tr><th>時間</th><th>回覆方式</th><th>問題</th><th>回覆字數</th><th>費用</th></tr>' . $list . '</table>' : '<p class="muted">還沒有紀錄。</p>') . '</section>';
  page('問毛哥 AI（LINE）', $b);
}
function ask_pin_fields(array $p): string {
  return '<label>觸發關鍵字（問題有包含就命中；多個用逗號隔開）<input name="pin_keys" maxlength="300" value="' . h(str_replace(',', '，', (string)$p['keywords'])) . '" placeholder="滷味，滷菜"></label>'
    . '<label>指定銘柄（輸入中文或日文名稱搜尋，點選後自動填入編號）<input name="pin_brand" inputmode="numeric" data-brand="one" value="' . h((string)$p['brand_id']) . '"></label>'
    . '<label>毛哥一句話（選填；沒填由 AI 用這支酒的資料自己講）<input name="pin_note" maxlength="200" value="' . h((string)$p['note']) . '"></label>'
    . '<label>到期日（選填，留空＝長期有效）<input name="pin_expires" type="date" value="' . h((string)($p['expires'] ?? '')) . '"></label>'
    . '<label class="c"><input type="checkbox" name="pin_on"' . ($p['enabled'] ? ' checked' : '') . '> 啟用</label>'
    . '<label class="c"><input type="checkbox" name="pin_coop"' . ($p['coop'] ? ' checked' : '') . '> 合作（店家或品牌付費合作；回覆自動標示「合作推薦」）</label>';
}
