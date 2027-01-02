<?php
// ---- 照片投稿：酒友在「掃條碼查酒」頁勾選同意後提供的酒標照片 ----
// 待審的照片只在資料庫（網站讀不到）；通過後寫到 uploads/：酒款沒有照片就成為主圖，已經有照片就放進候補，不自動換掉
declare(strict_types=1);
require_once dirname(__DIR__) . '/inc/photo.php';

function photo_row(PDO $db, int $id): ?array { $q = $db->prepare('SELECT * FROM photo_subs WHERE id = ?'); $q->execute([$id]); return $q->fetch() ?: null; }
function photo_sake(PDO $db, string $id): ?array {
  if (!preg_match('/^\d{6}-\d{3}$/D', $id)) return null;
  $q = $db->prepare('SELECT s.id, s.name, s.status, s.image, s.image_by, b.zh bz FROM sakes s LEFT JOIN brands b ON b.id = s.brand_id WHERE s.id = ?'); $q->execute([$id]); return $q->fetch() ?: null;
}
// 只刪 uploads/ 裡這個功能寫的檔案
function photo_unlink(string $url): void {
  if (strpos($url, UPLOAD_URL) !== 0) return; $n = substr($url, strlen(UPLOAD_URL));
  if (preg_match('/^\d{6}-[0-9a-f]{16}\.jpg$/D', $n)) @unlink(dirname(__DIR__) . '/uploads/' . $n);
}
function photo_log(PDO $db, string $me, string $what, array $r, array $extra = []): void {
  unset($r['img']); audit_any($db, $me, $what, 'photo_subs:' . $r['id'], $r, $extra ?: null);
}

function photos_page(PDO $db, string $me, string $csrf, bool $isPost): void {
  sakes_ready($db); photo_ready($db);
  // 縮圖：只有登入的後台看得到
  if (!$isPost && isset($_GET['img'])) {
    $q = $db->prepare('SELECT img FROM photo_subs WHERE id = ? AND img IS NOT NULL'); $q->execute([(int)$_GET['img']]); $b = $q->fetchColumn();
    if ($b === false) { http_response_code(404); exit; }
    header('Content-Type: image/jpeg'); header('Cache-Control: private, no-store'); header('Content-Disposition: inline'); echo $b; exit;
  }
  $back = 'p=photos' . (($_POST['view'] ?? $_GET['view'] ?? '') === 'done' ? '&view=done' : '');
  if ($isPost) {
    $do = post('do'); $r = photo_row($db, (int)post('id', 12)); if (!$r) go($back, '找不到這張照片。');
    if ($do === 'photo_ok' && $r['status'] === 'pending') { // 通過：可指定／修正對應酒款
      $s = photo_sake($db, trim(post('sake', 12))); if (!$s) go($back, '沒有通過：請填正確的酒款編號（例 000300-002）。');
      $im = @imagecreatefromstring((string)$r['img']); if (!$im) go($back, '沒有通過：照片讀不出來，請退件。');
      try { $url = upload_write($im); } catch (DomainException $e) { go($back, '沒有通過：' . $e->getMessage() . '。'); }
      $main = (string)$s['image'] === '';
      $db->beginTransaction();
      try {
        $db->prepare("UPDATE photo_subs SET status = 'approved', sake_id = ?, file = ?, img = NULL, reviewed_by = ?, reviewed_at = NOW() WHERE id = ? AND status = 'pending'")->execute([$s['id'], $url, $me, $r['id']]);
        if ($main) $db->prepare("UPDATE sakes SET image = ?, image_by = 'fan' WHERE id = ? AND image = ''")->execute([$url, $s['id']]);
        photo_log($db, $me, '通過酒友照片', $r, ['酒款' => $s['id'], '檔案' => $url, '成為主圖' => $main]); $db->commit();
      } catch (Throwable $e) { $db->rollBack(); photo_unlink($url); go($back, '沒有通過：資料庫發生錯誤。'); }
      go($back, $main ? '已通過，成為 ' . $s['id'] . ' 的酒款照片，網站' . site_eta() . '自動更新。' : '已通過。' . $s['id'] . ' 已經有照片，這張放進候補，不會自動換掉；要換請按「設為主圖」。');
    }
    if ($do === 'photo_reject' && $r['status'] === 'pending') { // 退件：照片直接刪除
      $db->prepare("DELETE FROM photo_subs WHERE id = ? AND status = 'pending'")->execute([$r['id']]); photo_log($db, $me, '退件酒友照片', $r);
      go($back, '已退件，照片已刪除。');
    }
    if ($do === 'photo_main' && $r['status'] === 'approved') { // 切換主圖：記下被換掉的，之後可以換回
      $s = photo_sake($db, (string)$r['sake_id']); if (!$s) go($back, '找不到對應的酒款。');
      if ((string)$s['image'] === (string)$r['file']) go($back, '這張已經是主圖了。');
      $db->beginTransaction();
      try {
        $db->prepare('UPDATE photo_subs SET replaced = ? WHERE id = ?')->execute([json_encode(['image' => (string)$s['image'], 'by' => (string)$s['image_by']], JSON_UNESCAPED_SLASHES), $r['id']]);
        $db->prepare("UPDATE sakes SET image = ?, image_by = 'fan' WHERE id = ?")->execute([$r['file'], $s['id']]);
        photo_log($db, $me, '酒友照片設為主圖', $r, ['酒款' => $s['id'], '原本的主圖' => $s['image']]); $db->commit();
      } catch (Throwable $e) { $db->rollBack(); go($back, '沒有切換：資料庫發生錯誤。'); }
      go($back, '已設為 ' . $s['id'] . ' 的主圖，網站' . site_eta() . '自動更新。');
    }
    if ($do === 'photo_restore' && $r['status'] === 'approved') { // 換回被這張換掉的主圖
      $s = photo_sake($db, (string)$r['sake_id']); $old = json_decode((string)$r['replaced'], true);
      if (!$s || !is_array($old) || (string)$s['image'] !== (string)$r['file']) go($back, '目前的主圖不是這張，沒有可以換回的。');
      $db->prepare('UPDATE sakes SET image = ?, image_by = ? WHERE id = ?')->execute([(string)($old['image'] ?? ''), ($old['by'] ?? '') === 'fan' ? 'fan' : '', $s['id']]);
      photo_log($db, $me, '換回原本的酒款主圖', $r, ['酒款' => $s['id'], '換回' => $old['image'] ?? '']);
      go($back, '已換回原本的主圖，網站' . site_eta() . '自動更新。');
    }
    if ($do === 'photo_delete' && isset($_POST['sure'])) { // 刪除：檔案一起刪；是主圖的話拿掉（有被換掉的就換回）
      $db->beginTransaction();
      try {
        if ($r['status'] === 'approved' && ($s = photo_sake($db, (string)$r['sake_id'])) && (string)$s['image'] === (string)$r['file']) {
          $old = json_decode((string)$r['replaced'], true); $oi = is_array($old) ? (string)($old['image'] ?? '') : '';
          $db->prepare('UPDATE sakes SET image = ?, image_by = ? WHERE id = ?')->execute([$oi, $oi !== '' && ($old['by'] ?? '') === 'fan' ? 'fan' : '', $s['id']]);
        }
        $db->prepare('DELETE FROM photo_subs WHERE id = ?')->execute([$r['id']]); photo_log($db, $me, '刪除酒友照片', $r); $db->commit();
      } catch (Throwable $e) { $db->rollBack(); go($back, '沒有刪除：資料庫發生錯誤。'); }
      if ($r['file'] !== '') photo_unlink((string)$r['file']);
      go($back, '已刪除，照片檔案已移除' . ($r['status'] === 'approved' ? '，網站' . site_eta() . '自動更新' : '') . '。');
    }
    go($back, '沒有這個動作。');
  }
  $done = ($_GET['view'] ?? '') === 'done';
  $n = (int)$db->query("SELECT COUNT(*) FROM photo_subs WHERE status = 'pending'")->fetchColumn(); $na = (int)$db->query("SELECT COUNT(*) FROM photo_subs WHERE status = 'approved'")->fetchColumn();
  $s = label_settings($db);
  $b = '<p><a href="?p=data&amp;e=sakes">← 回酒款</a></p><p class="tr-links"><a href="?p=photos"' . ($done ? '' : ' aria-current="page"') . '>待審（' . $n . '）</a><a href="?p=photos&amp;view=done"' . ($done ? ' aria-current="page"' : '') . '>已通過（' . $na . '）</a></p>'
    . '<p class="' . ($s['share'] && $s['on'] ? 'msg' : 'msg bad') . '">照片提供目前' . ($s['share'] && $s['on'] ? '開放中' : '沒有開放') . '（<a href="/manage/?p=site#label-ai">設定</a>）。每支酒款待審上限 ' . $s['shareCap'] . ' 張。</p>';
  $csel = function (string $id) { return '?p=data&amp;e=sakes&amp;id=' . h(rawurlencode($id)); };
  $srcName = ['shot' => '現拍', 'upload' => '上傳'];
  if (!$done) {
    $b .= '<div class="card ph-check"><h2>審核檢查清單</h2><ul><li>酒標正向、清楚，看得出是哪一支酒</li><li>不是賣場截圖、網路圖片或有浮水印的圖</li><li>沒有個資入鏡：人臉、住址、發票、車牌、收件單</li></ul><p class="muted">有疑慮就退件，退件會直接刪除照片。</p></div>';
    $q = $db->query("SELECT p.id, p.created_at, p.sake_id, p.brand_id, p.src, p.ai_read, p.w, p.h, s.name sn, s.image si, b.zh bz FROM photo_subs p LEFT JOIN sakes s ON s.id = p.sake_id LEFT JOIN brands b ON b.id = COALESCE(s.brand_id, p.brand_id) WHERE p.status = 'pending' ORDER BY p.id LIMIT 100");
    $b .= '<div class="ph-grid">';
    foreach ($q as $r) {
      $match = $r['sake_id'] !== '' && $r['sn'] !== null;
      $b .= '<div class="card ph-card"><a href="?p=photos&amp;img=' . (int)$r['id'] . '" target="_blank" rel="noopener"><img src="?p=photos&amp;img=' . (int)$r['id'] . '" alt="投稿照片 #' . (int)$r['id'] . '" loading="lazy"></a>'
        . '<dl><dt>提供時間</dt><dd>' . h((string)$r['created_at']) . '</dd><dt>來源</dt><dd>' . h($srcName[$r['src']] ?? '—') . '</dd><dt>辨識結果</dt><dd>'
        . ($match ? '<a href="' . $csel($r['sake_id']) . '">' . h($r['sake_id'] . ' ' . $r['bz'] . ' ' . $r['sn']) . '</a>' . ($r['si'] !== '' ? '<br><small class="muted">這支已經有照片：通過後放進候補</small>' : '') : '<b class="bad">未對應酒款</b>' . ($r['bz'] !== null ? '（銘柄：' . h($r['bz']) . '）' : ''))
        . '</dd>' . ($r['ai_read'] !== '' ? '<dt>AI 讀到</dt><dd>' . h($r['ai_read']) . '</dd>' : '') . '</dl>'
        . '<form method="post">' . $csrf . '<input type="hidden" name="id" value="' . (int)$r['id'] . '"><label>對應酒款編號（可修正）<input name="sake" value="' . h($match ? $r['sake_id'] : '') . '" placeholder="例 000300-002" pattern="\d{6}-\d{3}"></label>'
        . '<button name="do" value="photo_ok" class="ok">通過</button> <button name="do" value="photo_reject" class="no" data-confirm="確定退件？照片會直接刪除。">退件（刪除照片）</button></form></div>';
    }
    $b .= '</div>' . ($n ? '' : '<p class="muted">沒有待審的照片。</p>');
    page('照片投稿', $b);
  }
  $q = $db->query("SELECT p.*, s.name sn, s.image si, b.zh bz FROM photo_subs p LEFT JOIN sakes s ON s.id = p.sake_id LEFT JOIN brands b ON b.id = s.brand_id WHERE p.status = 'approved' ORDER BY p.sake_id, p.id DESC LIMIT 300");
  $b .= '<div class="ph-grid">';
  foreach ($q as $r) {
    $isMain = $r['si'] !== null && (string)$r['si'] === (string)$r['file'];
    $b .= '<div class="card ph-card"><img src="' . h((string)$r['file']) . '" alt="酒友照片 #' . (int)$r['id'] . '" loading="lazy"><dl><dt>酒款</dt><dd><a href="' . $csel((string)$r['sake_id']) . '">' . h($r['sake_id'] . ' ' . $r['bz'] . ' ' . $r['sn']) . '</a></dd><dt>狀態</dt><dd>' . ($isMain ? '<b>主圖</b>' : '候補') . '</dd><dt>審核</dt><dd>' . h((string)$r['reviewed_by'] . ' ' . (string)$r['reviewed_at']) . '</dd></dl>'
      . '<form method="post">' . $csrf . '<input type="hidden" name="view" value="done"><input type="hidden" name="id" value="' . (int)$r['id'] . '">'
      . ($isMain ? ($r['replaced'] !== '' && (json_decode((string)$r['replaced'], true)['image'] ?? '') !== '' ? '<button name="do" value="photo_restore">換回原本的主圖</button> ' : '') : '<button name="do" value="photo_main" class="ok">設為主圖</button> ')
      . '<label class="c"><input type="checkbox" name="sure"> 確定刪除</label><button name="do" value="photo_delete" class="no">刪除</button></form></div>';
  }
  page('照片投稿：已通過', $b . '</div>' . ($na ? '' : '<p class="muted">還沒有通過的照片。</p>'));
}
