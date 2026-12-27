<?php
// 後台「備份與匯出」：每日加密備份的設定與下載，以及手動下載
declare(strict_types=1);

function bk_cron(string $file = 'backup-run.php'): string { // 用和網站相同版本的 PHP
  $php = PHP_BINDIR . '/php'; if (!@is_executable($php)) $php = '/usr/local/bin/php';
  return $php . ' -q ' . dirname(__DIR__) . '/inc/' . $file;
}
function bk_send(string $name, string $data): void {
  header('Content-Type: application/octet-stream'); header('Content-Disposition: attachment; filename="' . $name . '"'); header('Content-Length: ' . strlen($data)); echo $data; exit;
}
function backup_page(PDO $db, string $me, string $csrf, bool $isPost): void {
  if ($isPost) {
    @ini_set('memory_limit', '256M'); $do = post('do'); $s = bk_state();
    if ($do === 'dl_backup' || $do === 'dl_site') {
      try { $out = $do === 'dl_site' ? export_json($db) : backup_sql($db); } catch (Throwable $e) { go('p=backup', '產生檔案失敗，沒有下載。'); }
      bk_send($do === 'dl_site' ? 'sakego-site-data-' . gmdate('Ymd-His', time() + 28800) . '.json' : 'sakego-db-backup-' . gmdate('Ymd-His', time() + 28800) . '.sql', $out);
    }
    if ($do === 'bk_key') {
      $k = bk_pub(post('pub', 2000)); if (!$k) go('p=backup', '沒有設定：請先在第 2 步選私鑰檔案。');
      if (($s['kid'] ?? '') === $k[1]) go('p=backup', '沒有變動：目前用的就是這組鑰匙。');
      try { bk_state_set(['pub' => $k[0], 'kid' => $k[1], 'pub_at' => time(), 'error' => '']); } catch (Throwable $e) { go('p=backup', '沒有設定：主機無法建立備份資料夾。'); }
      sec_audit($db, $me, '設定備份鑰匙');
      try { bk_make($db); } catch (Throwable $e) { go('p=backup', '鑰匙已設定，但第一份備份沒有成功，請按「現在備份一次」再試。'); }
      go('p=backup', '鑰匙已設定，第一份加密備份也做好了。');
    }
    if ($do === 'bk_now') {
      try { bk_make($db); } catch (Throwable $e) { go('p=backup', $e->getMessage() === 'busy' ? '另一個備份正在進行，請稍後再看。' : '備份失敗，原本的備份檔都還在。'); }
      sec_audit($db, $me, '手動加密備份'); go('p=backup', '加密備份完成。');
    }
    if ($do === 'bk_link' && !empty($s['pub'])) {
      $x = bin2hex(random_bytes(32));
      try { bk_state_set(['dl' => hash('sha256', $x)]); } catch (Throwable $e) { go('p=backup', '沒有產生連線檔，請再試一次。'); }
      sec_audit($db, $me, '產生備份連線檔'); $host = (string)preg_replace('/[^A-Za-z0-9.:-]/', '', (string)($_SERVER['HTTP_HOST'] ?? ''));
      bk_send('sakego-backup-link.txt', 'https://' . $host . "/manage/backup-files.php\r\n" . $x . "\r\n");
    }
    if ($do === 'gh_now') {
      try { $r = notify_site($db, true); } catch (Throwable $e) { $r = '檢查失敗'; }
      if ($r !== 'sent') go('p=backup', '沒有通知：' . ($r === 'off' ? '設定檔沒有 github_token，或格式不對' : $r) . '。');
      sec_audit($db, $me, '通知網站更新'); go('p=backup', '已通知 GitHub。資料有變動時，網站會在幾分鐘內更新。');
    }
    if ($do === 'bk_get') { $n = post('f', 60); foreach (bk_files() as $f) if ($f['name'] === $n) bk_send($f['name'], (string)file_get_contents(bk_dir() . '/' . $f['name'])); }
    go('p=backup', '沒有執行任何動作。');
  }
  $s = bk_state(); $on = !empty($s['pub']); $t = function (int $x): string { return gmdate('Y-m-d H:i', $x + 28800); };
  $key = '<form method="post">' . $csrf . '<p>1. 產生一組鑰匙，私鑰會下載到這台電腦。</p><button type="button" id="bk-make">產生並下載私鑰</button><p>2. 選剛才下載的檔案，確認真的有存好。檔案不會上傳。</p><input type="file" id="bk-file" accept=".pem"><input type="hidden" name="pub" id="bk-pub"><p id="bk-msg" class="msg" role="status" hidden></p><p><button name="do" value="bk_key" id="bk-save" class="ok" disabled>開始使用這組鑰匙</button></p><p><b>私鑰請存在電腦以外的地方，例如隨身碟，並多留一份。私鑰不見，用它加密的備份就永遠打不開。</b></p></form>';
  $b = '<div class="card"><h2>每日加密備份</h2>';
  if (!$on) $b .= '<p>主機每天自動備份並加密，保留 ' . BK_DAYS . ' 天。只有你的私鑰能解開。請先設定鑰匙：</p>' . $key;
  else {
    $l = bk_files(); $pulled = (int)@filemtime(bk_dir() . '/pulled');
    if (bk_late()) $b .= '<p class="msg bad">超過 48 小時沒有新的備份。請按「現在備份一次」，並檢查主機的 Cron 工作。</p>';
    if (!empty($s['error'])) $b .= '<p class="msg bad">上一次備份失敗：' . h($s['error']) . '</p>';
    $b .= '<table><tr><th>備份時間<th>大小<th></tr>'; foreach ($l as $f) $b .= '<tr><td>' . h($t($f['at'])) . '<td>' . h(number_format($f['size'] / 1024)) . ' KB<td><form method="post">' . $csrf . '<input type="hidden" name="f" value="' . h($f['name']) . '"><button name="do" value="bk_get">下載</button></form></tr>';
    $b .= '</table>' . ($l ? '' : '<p>還沒有備份檔。</p>') . '<p>電腦上次來取備份：' . ($pulled ? h($t($pulled)) : '還沒有') . '。鑰匙代號：' . h($s['kid'] ?? '') . '</p><form method="post">' . $csrf . '<button name="do" value="bk_now" class="ok">現在備份一次</button></form>'
      . '<h2>主機每天自動執行</h2><p>在 cPanel →「Cron 工作」新增一筆：分鐘 20、小時 3，其他填 *，指令貼這一行：</p><p><code>' . h(bk_cron()) . '</code></p>'
      . '<h2>自動取回到電腦</h2><form method="post">' . $csrf . '<p>連線檔讓電腦每天自動下載加密備份。它只能下載加密過的檔案；重新產生後，舊的會失效。</p><button name="do" value="bk_link">產生連線檔</button></form>'
      . '<h2>打開備份</h2><p><a href="/manage/backup-open.html" download="杉玉錄備份解密工具.html">下載解密工具</a>，和私鑰放在一起。網站壞掉時也能用。</p>'
      . '<details><summary>更換鑰匙</summary><p>更換後，新的備份改用新私鑰；舊的備份仍要用舊私鑰才打得開。</p>' . $key . '</details>';
  }
  $n = nt_state(); $run = (int)($n['run'] ?? 0); $live = $run > time() - 2400; $err = (string)($n['err'] ?? '');
  $w = '<div class="card"><h2>網站自動更新</h2><p>主機每 10 分鐘檢查一次，資料有變動就通知 GitHub 重新產生網站。沒有設定時，改由 GitHub 自己檢查，常會晚好幾小時。</p>'
    . (gh_token() === '' ? '<p class="msg">還沒設定：設定檔需要 <code>github_token</code>。</p>' : ($err !== '' ? '<p class="msg bad">上次通知失敗：' . h($err) . '</p>' : '<p class="msg' . ($live ? '">正常。上次檢查：' . h($t($run)) : ' bad">主機排程沒有在執行，請到 cPanel 新增下面這一筆。') . '</p>')
      . (!empty($n['exp']) ? '<p>GitHub 金鑰到期日：' . h($n['exp']) . '。到期前請換新的。</p>' : ''))
    . '<p>cPanel →「Cron 工作」：分鐘 <code>*/10</code>，其他填 *，指令貼這一行：</p><p><code>' . h(bk_cron('notify-run.php')) . '</code></p><form method="post">' . $csrf . '<button name="do" value="gh_now">現在通知一次</button></form></div>';
  page('備份與匯出', $b . '</div>' . $w . '<form method="post" class="card">' . $csrf . '<h2>手動下載資料庫備份（沒有加密）</h2><p>包含所有資料、審核結果和操作紀錄，不含管理員帳號和驗證碼；聯絡訊息和不公開的店家手機以加密狀態備份，要有原本的 data_key 才打得開。檔案內有未公開店家的資料，請不要外傳。</p><button name="do" value="dl_backup">下載資料庫備份</button><p>還原方式：在 phpMyAdmin 選這個資料庫 → 匯入備份檔。匯入後，現有資料會被備份內容取代。</p></form>'
    . '<form method="post" class="card">' . $csrf . '<h2>網站資料</h2><p>用來重建網站頁面，只包含已通過審核的店家和可公開的電話；專欄草稿也會包含在內。</p><button name="do" value="dl_site">下載網站資料</button></form><script type="module" src="/manage/backup.js?v=' . substr((string)md5_file(__DIR__ . '/backup.js'), 0, 10) . '"></script>');
}