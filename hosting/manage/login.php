<?php
// 後台登入：密碼 → 驗證碼。設定好 data_key 之後，沒綁定驗證碼的帳號不能使用任何後台功能
declare(strict_types=1);
require_once dirname(__DIR__) . '/inc/secure.php';

function login_done(PDO $db, string $u, bool $otp): void {
  session_regenerate_id(true);
  foreach (['pre', 'pre_at', 'enroll', 'rebind_at'] as $k) unset($_SESSION[$k]);
  $_SESSION['user'] = $u; $_SESSION['otp'] = $otp; $_SESSION['seen'] = time(); $_SESSION['csrf'] = bin2hex(random_bytes(24));
  sec_audit($db, $u, '登入');
}
// 通過才會回傳帳號；其他情況直接顯示登入畫面並結束
function login_gate(PDO $db, string $csrf, bool $isPost): string {
  $me = (string)($_SESSION['user'] ?? ''); $do = $isPost ? post('do') : '';
  if ($me !== '' && time() - (int)($_SESSION['seen'] ?? 0) > 7200) { $me = ''; unset($_SESSION['user'], $_SESSION['otp']); }
  if ($me !== '' && !empty($_SESSION['otp'])) { $_SESSION['seen'] = time(); return $me; }
  foreach (OTP_TABLES as $t) $db->exec($t);
  if ($me !== '') {
    if (!data_key_ready() && !otp_row($db, $me)) { $_SESSION['seen'] = time(); return $me; } // 還沒設定金鑰：照舊只用密碼
    unset($_SESSION['user']); $_SESSION['pre'] = $me; $_SESSION['pre_at'] = time(); if ($do !== '') go('');
  }
  $pre = time() - (int)($_SESSION['pre_at'] ?? 0) <= 600 ? (string)($_SESSION['pre'] ?? '') : ''; $e = '';
  if ($pre === '') {
    if ($do === 'login') {
      $u = post('u', 50);
      $db->exec('DELETE FROM login_attempts WHERE at < NOW() - INTERVAL 1 DAY');
      $q = $db->prepare('SELECT COUNT(*) FROM login_attempts WHERE username = ? AND at > NOW() - INTERVAL 15 MINUTE'); $q->execute([$u]);
      if ((int)$q->fetchColumn() >= 10) $e = '嘗試太多次，請 15 分鐘後再試。';
      else {
        $q = $db->prepare('SELECT username, password_hash FROM admin_users WHERE username = ? AND active = 1'); $q->execute([$u]); $r = $q->fetch();
        if ($r && password_verify((string)($_POST['pw'] ?? ''), $r['password_hash'])) {
          if (!data_key_ready() && !otp_row($db, $r['username'])) { login_done($db, $r['username'], false); go(''); }
          session_regenerate_id(true); unset($_SESSION['enroll']); $_SESSION['pre'] = $r['username']; $_SESSION['pre_at'] = time(); $_SESSION['csrf'] = bin2hex(random_bytes(24)); go('');
        }
        $db->prepare('INSERT INTO login_attempts (username) VALUES (?)')->execute([$u]); if ($r) sec_audit($db, $r['username'], '密碼錯誤');
        usleep(500000); $e = '帳號或密碼不正確。';
      }
    }
    page('登入', ($e ? '<p class="msg bad">' . h($e) . '</p>' : '') . '<form method="post" class="card">' . $csrf . '<label>帳號<input name="u" required autocomplete="username"></label><label>密碼<input name="pw" type="password" required autocomplete="current-password"></label><button name="do" value="login" class="ok">登入</button></form>', false);
  }
  if ($do === 'login_cancel') { unset($_SESSION['pre'], $_SESSION['pre_at'], $_SESSION['enroll']); go(''); }
  $cancel = '<form method="post">' . $csrf . '<button name="do" value="login_cancel">回到登入畫面</button></form>';
  if (!data_key_ready()) fail('設定檔的 data_key 不見了或格式不對，無法檢查驗證碼。請把原本的金鑰放回設定檔。', 503);
  if (!otp_row($db, $pre)) enroll_page($db, $pre, $csrf, $isPost, false, $cancel);
  if ($do === 'otp') {
    try { [$ok, $e, $rec] = otp_check($db, $pre, post('code', 30)); }
    catch (Throwable $x) { fail('驗證碼資料打不開，設定檔的 data_key 可能和原本的不同。請放回原本的金鑰。', 503); }
    if ($ok) { login_done($db, $pre, true); go('', $rec ? '已用備援碼登入，還剩 ' . recovery_left($db, $pre) . ' 組。手機遺失的話，請到「登入安全」重新綁定。' : ''); }
  }
  page('輸入驗證碼', ($e ? '<p class="msg bad">' . h($e) . '</p>' : '') . '<form method="post" class="card">' . $csrf
    . '<label>手機 App 上的 6 位數字<input name="code" required autofocus autocomplete="one-time-code" maxlength="12"></label><p>手機不在身邊時，可以改填一組備援碼。</p><button name="do" value="otp" class="ok">確認</button></form>' . $cancel, false);
}
// 綁定手機。重新綁定時，新手機確認成功之前，舊的仍然有效
function enroll_page(PDO $db, string $u, string $csrf, bool $isPost, bool $rebind, string $extra = ''): void {
  if (!is_string($_SESSION['enroll'] ?? null)) $_SESSION['enroll'] = bin2hex(random_bytes(20));
  $secret = (string)hex2bin($_SESSION['enroll']); $e = '';
  if ($isPost && post('do') === 'otp_bind') {
    $step = totp_step($secret, (string)preg_replace('/\s+/', '', post('code', 12)), time());
    if ($step === 0) { usleep(500000); $e = '數字不正確。請確認手機的時間設為「自動」，再輸入 App 上目前顯示的數字。'; }
    else {
      $db->beginTransaction();
      try {
        if ($rebind) $db->prepare('DELETE FROM admin_otp WHERE username = ?')->execute([$u]);
        $db->prepare('INSERT INTO admin_otp (username, secret_enc, last_step) VALUES (?,?,?)')->execute([$u, enc($secret, 'otp:' . $u), $step]);
        $codes = recovery_new($db, $u); sec_audit($db, $u, $rebind ? '重新綁定驗證碼' : '綁定驗證碼'); $db->commit();
      } catch (Throwable $x) { if ($db->inTransaction()) $db->rollBack(); fail('沒有綁定成功，請重新登入再試一次。'); }
      login_done($db, $u, true); codes_page($codes, '綁定完成。');
    }
  }
  $b32 = base32($secret); $uri = 'otpauth://totp/Sakego:' . rawurlencode($u) . '?secret=' . $b32 . '&issuer=Sakego&algorithm=SHA1&digits=6&period=30';
  page('綁定手機驗證碼', ($e ? '<p class="msg bad">' . h($e) . '</p>' : '') . '<form method="post" class="card">' . $csrf
    . '<p>1. 打開手機的 Google Authenticator 或 Microsoft Authenticator，選「新增帳號」→「掃描 QR 碼」。</p><canvas id="qr" class="qr" data-uri="' . h($uri) . '" role="img" aria-label="驗證碼設定用 QR code"></canvas>'
    . '<p>不能掃描時，在 App 選「手動輸入金鑰」，帳號填 ' . h($u) . '，金鑰填：<br><code>' . h(trim(chunk_split($b32, 4, ' '))) . '</code></p>'
    . '<label>2. 輸入 App 上顯示的 6 位數字<input name="code" required autocomplete="one-time-code" maxlength="8"></label><button name="do" value="otp_bind" class="ok">完成綁定</button></form>' . $extra . '<script type="module" src="/manage/otp.js"></script>', $rebind);
}
function codes_page(array $codes, string $msg): void {
  $l = ''; foreach ($codes as $c) $l .= '<li><code>' . h($c) . '</code></li>';
  page('請保存備援碼', '<p class="msg">' . h($msg) . '</p><div class="card"><p><b>這 10 組備援碼只會顯示這一次。</b>手機遺失或換手機時，可以用其中一組代替驗證碼，每組只能用一次。</p><ol>' . $l . '</ol><p>請抄下來或列印，放在手機以外的安全地方，不要貼到聊天。</p><p><a href="/manage/">我已經保存好了，進入後台</a></p></div>', false);
}
function security_page(PDO $db, string $me, string $csrf, bool $isPost): void {
  if (empty($_SESSION['otp'])) {
    if (!crypto_ok()) page('登入安全', '<p class="msg bad">主機的 PHP 沒有需要的加密功能（OpenSSL AES-256-GCM），還不能啟用驗證碼。</p>');
    $bad = (string)(app_config()['data_key'] ?? '') !== '';
    page('登入安全', ($bad ? '<p class="msg bad">設定檔的 data_key 格式不對，應該是 64 個 0–9、a–f 的字元。</p>' : '') . '<div class="card"><h2>啟用手機驗證碼</h2><p>1. 複製下面這一行。每次重新整理都會換一組，用哪一組都可以：</p><p><code>' . h("  'data_key' => '" . bin2hex(random_bytes(32)) . "',") . '</code></p>'
      . '<p>2. <b>先把這一行另外保存一份</b>（例如密碼管理程式）。遺失的話，之後加密的個資會永遠打不開。不要貼到聊天。</p><p>3. 到 cPanel 的檔案管理員，編輯 sakego-config.php，貼在 <code>];</code> 的上一行，儲存。</p><p>4. 等幾秒，回到這裡重新整理，就會出現 QR code。還是這個畫面的話，過一分鐘再試一次，不用重貼。</p><p><a href="/manage/?p=security">重新整理</a></p></div>');
  }
  if (time() - (int)($_SESSION['rebind_at'] ?? 0) <= 600) enroll_page($db, $me, $csrf, $isPost, true);
  $e = '';
  if ($isPost && in_array(post('do'), ['otp_codes', 'otp_rebind'], true)) {
    try { [$ok, $e] = otp_check($db, $me, post('code', 30)); } catch (Throwable $x) { fail('驗證碼資料打不開，設定檔的 data_key 可能和原本的不同。', 503); }
    if ($ok && post('do') === 'otp_rebind') { unset($_SESSION['enroll']); $_SESSION['rebind_at'] = time(); go('p=security'); }
    if ($ok) {
      $db->beginTransaction();
      try { $codes = recovery_new($db, $me); sec_audit($db, $me, '重新產生備援碼'); $db->commit(); } catch (Throwable $x) { $db->rollBack(); fail('沒有產生成功，原本的備援碼仍然有效。'); }
      $_SESSION['csrf'] = bin2hex(random_bytes(24)); codes_page($codes, '已產生新的備援碼，舊的全部失效。');
    }
  }
  $code = '<label>目前的驗證碼（或一組備援碼）<input name="code" required autocomplete="one-time-code" maxlength="12"></label>';
  page('登入安全', ($e ? '<p class="msg bad">' . h($e) . '</p>' : '') . '<p>手機驗證碼已啟用，備援碼還剩 ' . recovery_left($db, $me) . ' 組。</p>'
    . '<form method="post" class="card">' . $csrf . '<h2>重新產生備援碼</h2><p>會換成新的 10 組，舊的全部失效。</p>' . $code . '<button name="do" value="otp_codes" class="ok">重新產生</button></form>'
    . '<form method="post" class="card">' . $csrf . '<h2>換手機</h2><p>確認後會出現新的 QR code。新手機綁定成功之前，舊手機仍然有效。</p>' . $code . '<button name="do" value="otp_rebind">重新綁定</button></form>');
}
