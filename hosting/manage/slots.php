<?php
// 銘柄頁「在台灣哪裡買」：每支銘柄各自的店家順序與「贊助」標示
declare(strict_types=1);

// 第一次打開時補上兩個欄位。預設值＝沒設定，不會改變現在的順序；還沒補上之前，網站和 API 照原規則排
function slots_ready(PDO $db): void {
  if ($db->query("SHOW COLUMNS FROM shop_brands LIKE 'sponsored'")->fetch()) return;
  $db->exec('ALTER TABLE shop_brands ADD COLUMN sort_order INT NULL, ADD COLUMN sponsored TINYINT(1) NOT NULL DEFAULT 0');
}
// 這支銘柄的店家，順序和網站相同（包含還沒公開的店）
function slot_shops(PDO $db, int $bid): array {
  $q = $db->prepare("SELECT s.id, s.name, s.type, s.city, s.tier, s.sort_order AS shop_order, s.review_status, sb.sort_order, sb.sponsored,
    EXISTS (SELECT 1 FROM public_shops p WHERE p.id = s.id AND (p.date_from IS NULL OR p.date_from <= ?) AND (p.date_until IS NULL OR p.date_until >= ?)) AS live
    FROM shop_brands sb JOIN shops s ON s.id = sb.shop_id WHERE sb.brand_id = ? ORDER BY s.seq");
  $today = gmdate('Y-m-d', time() + 8 * 3600); $q->execute([$today, $today, $bid]); $l = [];
  foreach ($q as $r) { $x = slot_of($r); $l[] = ['id' => (int)$r['id'], 'name' => $r['name'], 'type' => $r['type'], 'city' => $r['city'], 'tier' => $r['tier'], 'order' => $r['shop_order'] === null ? 999 : (int)$r['shop_order'], 'status' => $r['review_status'], 'live' => (bool)$r['live'], 'slots' => $x ? [$bid => $x] : []]; }
  return shop_sort($l, $bid);
}
function slot_log(array $list, int $bid): array { // 操作紀錄：只記有設定的店
  $o = []; foreach ($list as $s) if (isset($s['slots'][$bid])) $o[] = $s['name'] . '（' . ($s['slots'][$bid][0] ?? '沒填順序') . ($s['slots'][$bid][1] ? '・贊助' : '') . '）';
  return $o;
}
function slots_page(PDO $db, string $me, string $csrf, bool $isPost): void {
  try { slots_ready($db); } catch (Throwable $e) { page('哪裡買排序', '<p class="msg bad">資料表沒有更新成功，這個功能暫時不能用。網站維持原本的順序。</p>'); }
  $bid = isset($_GET['b']) && is_string($_GET['b']) ? (int)$_GET['b'] : 0;
  if ($bid > 0) {
    $q = $db->prepare('SELECT b.id, b.zh, b.name, w.zh AS wz FROM brands b LEFT JOIN breweries w ON w.id = b.brewery_id WHERE b.id = ? AND b.seq IS NOT NULL'); $q->execute([$bid]); $br = $q->fetch();
    if (!$br) go('p=slots', '找不到這支銘柄。');
    if ($isPost) {
      if (post('do') !== 'slots_save') go('p=slots&b=' . $bid, '沒有這個動作。');
      $in = is_array($_POST['order'] ?? null) ? $_POST['order'] : []; $sp = is_array($_POST['sp'] ?? null) ? $_POST['sp'] : [];
      $db->beginTransaction();
      try {
        $q = $db->prepare('SELECT shop_id FROM shop_brands WHERE brand_id = ? FOR UPDATE'); $q->execute([$bid]); $have = array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
        $before = slot_log(slot_shops($db, $bid), $bid); $u = $db->prepare('UPDATE shop_brands SET sort_order = ?, sponsored = ? WHERE brand_id = ? AND shop_id = ?');
        foreach ($have as $sid) {
          if (!isset($in[$sid])) continue; // 畫面打開之後才加進來的店，不動
          $v = is_string($in[$sid]) ? trim(mb_convert_kana($in[$sid], 'as', 'UTF-8')) : 'x';
          if (!preg_match('/^([1-9]\d{0,3})?$/', $v)) throw new DomainException('順序請填 1 到 9999 的整數，或留空。');
          $u->execute([$v === '' ? null : (int)$v, isset($sp[$sid]) ? 1 : 0, $bid, $sid]);
        }
        $after = slot_log(slot_shops($db, $bid), $bid);
        if ($before !== $after) msg_audit($db, $me, '調整哪裡買順序', 'brand:' . $bid, ['銘柄' => $br['zh'], '版位' => $before], ['版位' => $after]);
        $db->commit();
      } catch (DomainException $e) { $db->rollBack(); go('p=slots&b=' . $bid, '沒有儲存：' . $e->getMessage()); }
      catch (Throwable $e) { $db->rollBack(); go('p=slots&b=' . $bid, '沒有儲存：資料庫發生錯誤，順序維持原狀。'); }
      go('p=slots&b=' . $bid, $before === $after ? '沒有變動。' : '已儲存。API 與 LINE 已經更新，網站頁面' . site_eta() . '更新。');
    }
    $list = slot_shops($db, $bid); $n = 0;
    $b = '<p><a href="?p=slots">← 回銘柄列表</a>｜' . h($br['wz'] ?? '') . '｜<a href="/brand/' . $bid . '/" target="_blank" rel="noopener">看網站上的銘柄頁</a></p>';
    if (!$list) page($br['zh'] . '：哪裡買排序', $b . '<p>還沒有店家販售這支酒。請先到「店家審核」打開店家，在「銘柄編號」加上 ' . $bid . '。</p>');
    $b .= '<div class="card"><p>排列方式：<b>贊助</b>的店在最前面，再來是有填順序的店，其餘照原本的規則。順序的數字越小越前面，留空就是不指定。</p><p>這裡的設定只影響這一支酒。勾選「贊助」後，網站、API 和 LINE 都會標示「贊助」。</p></div>'
      . '<form method="post">' . $csrf . '<table><tr><th>目前位置<th>店家<th>順序<th>贊助</tr>';
    foreach ($list as $s) {
      $x = $s['slots'][$bid] ?? [null, false];
      $b .= '<tr><td class="n1">' . ($s['live'] ? ++$n : '—') . '<td><a href="?shop=' . $s['id'] . '">' . h($s['name']) . '</a>' . ($s['tier'] !== '免費' ? ' <span class="tag pending">整家店：' . h($s['tier']) . '・贊助</span>' : '') . ($s['live'] ? '' : ' <span class="tag">目前不公開</span>') . '<br><small>' . h($s['type'] . '・' . $s['city']) . '</small>'
        . '<td><input class="num" name="order[' . $s['id'] . ']" value="' . h($x[0] ?? '') . '" inputmode="numeric" maxlength="4" placeholder="不指定" aria-label="' . h($s['name']) . ' 的順序"><td><label class="c"><input type="checkbox" name="sp[' . $s['id'] . ']"' . ($x[1] ? ' checked' : '') . '> 贊助</label></tr>';
    }
    page($br['zh'] . '：哪裡買排序', $b . '</table><div class="bar"><button name="do" value="slots_save" class="ok">儲存順序</button></div></form>');
  }
  if ($isPost) go('p=slots', '沒有這個動作。');
  $s = is_string($_GET['q'] ?? null) ? mb_substr(trim($_GET['q']), 0, 40, 'UTF-8') : ''; $like = '%' . addcslashes($s, '%_\\') . '%';
  $q = $db->prepare('SELECT b.id, b.zh, b.name, w.zh AS wz, COUNT(*) AS n, SUM(sb.sponsored) AS sp, COUNT(sb.sort_order) AS so FROM shop_brands sb JOIN brands b ON b.id = sb.brand_id LEFT JOIN breweries w ON w.id = b.brewery_id
    WHERE b.seq IS NOT NULL AND (b.zh LIKE ? OR b.name LIKE ? OR w.zh LIKE ?) GROUP BY b.id, b.zh, b.name, w.zh ORDER BY (SUM(sb.sponsored) + COUNT(sb.sort_order) > 0) DESC, COUNT(*) DESC, b.id LIMIT 300');
  $q->execute([$like, $like, $like]); $rows = $q->fetchAll();
  $b = '<p>設定每支酒「在台灣哪裡買」的店家順序和贊助標示。這裡列出有店家販售的銘柄，設定過的排在前面。</p><form class="bar"><input type="hidden" name="p" value="slots"><input name="q" value="' . h($s) . '" placeholder="銘柄或酒造名稱" aria-label="銘柄或酒造名稱"><button>搜尋</button></form>';
  if (!$rows) page('哪裡買排序', $b . '<p>沒有符合的銘柄。</p>');
  $b .= '<table><tr><th>銘柄<th>酒造<th>店家數<th>設定</tr>';
  foreach ($rows as $r) $b .= '<tr><td><a href="?p=slots&amp;b=' . (int)$r['id'] . '">' . h($r['zh']) . '</a>' . ($r['name'] !== $r['zh'] ? ' <small>' . h($r['name']) . '</small>' : '') . '<td>' . h($r['wz'] ?? '') . '<td>' . (int)$r['n'] . ' 家<td>' . ((int)$r['sp'] ? '<span class="tag pending">贊助 ' . (int)$r['sp'] . ' 家</span> ' : '') . ((int)$r['so'] ? '<span class="tag">已排順序 ' . (int)$r['so'] . ' 家</span>' : '') . '</tr>';
  page('哪裡買排序', $b . '</table>');
}
