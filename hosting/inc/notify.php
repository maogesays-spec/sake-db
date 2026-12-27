<?php
// 資料庫有變動時，主機主動請 GitHub 執行「檢查資料庫變動」（db-watch.yml）；要不要重新發布仍由它判斷。
// GitHub 自己的排程常延遲好幾小時，所以改由主機準時通知；GitHub 的排程保留當備援。
// 設定檔的 github_token：Fine-grained token，只給 sake-db 的 Actions 讀寫權限，不能改程式碼
declare(strict_types=1);
require_once __DIR__ . '/backup.php';
require_once __DIR__ . '/sync.php';

const GH_DISPATCH = 'https://api.github.com/repos/maogesays-spec/sake-db/actions/workflows/db-watch.yml/dispatches';

function gh_token(): string { $t = app_config()['github_token'] ?? ''; return is_string($t) && preg_match('/^github_pat_[A-Za-z0-9_]{40,}$/D', $t) ? $t : ''; }
function nt_state(): array { $s = json_decode((string)@file_get_contents(bk_dir() . '/site.json'), true); return is_array($s) ? $s : []; }
function nt_state_set(array $x): void {
  if (!is_dir(bk_dir())) bk_state_set([]);
  bk_write('site.json', json_encode($x + nt_state(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
}
// 回傳 [錯誤訊息（空白＝成功）, 金鑰到期日]
function gh_dispatch(): array {
  $k = gh_token(); if ($k === '') return ['設定檔沒有 github_token，或格式不對', '']; if (!function_exists('curl_init')) return ['主機沒有 curl', ''];
  $u = GH_DISPATCH; $t = (string)(app_config()['github_test_url'] ?? ''); if (preg_match('#^http://127\.0\.0\.1:\d+/$#D', $t)) $u = $t; // 只給自動測試用，只能是本機
  $exp = ''; $h = curl_init($u);
  curl_setopt_array($h, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => '{"ref":"main"}', CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_CONNECTTIMEOUT => 5,
    CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $k, 'Accept: application/vnd.github+json', 'Content-Type: application/json', 'User-Agent: sakego-host'],
    CURLOPT_HEADERFUNCTION => function ($c, $l) use (&$exp) { if (preg_match('/^github-authentication-token-expiration:\s*(\d{4}-\d{2}-\d{2})/i', $l, $m)) $exp = $m[1]; return strlen($l); }]);
  curl_exec($h); $s = (int)curl_getinfo($h, CURLINFO_HTTP_CODE);
  if ($s >= 200 && $s < 300) return ['', $exp];
  return [[0 => '連不上 GitHub', 401 => '金鑰無效或已過期', 403 => '金鑰沒有 sake-db 的 Actions 寫入權限', 404 => '金鑰沒有 sake-db 的 Actions 寫入權限'][$s] ?? 'GitHub 回應 ' . $s, $exp];
}
// 回傳 off（沒設定）、same（沒變動）、wait（剛通知過）、sent（已通知）或錯誤訊息
function notify_site(PDO $db, bool $force = false, ?int $now = null): string {
  if (gh_token() === '') return 'off';
  $now = $now ?? time(); $s = nt_state(); $want = data_rev($db); $have = trim((string)@file_get_contents(dirname(__DIR__) . '/data/db-rev.txt'));
  if (!$force) {
    if ($want === $have) { nt_state_set(['run' => $now, 'rev' => '']); return 'same'; }
    if (($s['rev'] ?? '') === $want && $now - (int)($s['sent'] ?? 0) < 1800) { nt_state_set(['run' => $now]); return 'wait'; } // 同一份變動 30 分鐘內不重複通知
  }
  [$e, $exp] = gh_dispatch();
  nt_state_set(($force ? [] : ['run' => $now]) + ($e === '' ? ['rev' => $want, 'sent' => $now, 'err' => '', 'exp' => $exp] : ['err' => $e]));
  return $e === '' ? 'sent' : $e;
}
// 後台顯示的更新時間：主機排程有在跑、上次也沒有失敗，才說 20 分鐘
function site_eta(): string { $s = nt_state(); return gh_token() !== '' && ($s['err'] ?? '') === '' && time() - (int)($s['run'] ?? 0) < 2400 ? '約 20 分鐘內' : '幾小時內'; }
