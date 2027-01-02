// 主機通知 GitHub 更新網站：沒變動不通知、有變動通知一次、失敗有說明、金鑰不外洩
import { spawn } from 'node:child_process';
import { createServer } from 'node:http';
import { randomBytes } from 'node:crypto';
import { join } from 'node:path';
import { readFileSync, writeFileSync, existsSync, rmSync } from 'node:fs';
import { ROOT, URL0, sql, setup, pass, config, t, rnd, Browser, code, settle, secretOf, serve, finish } from './lib.mjs';

let status = 204; const seen = []; const gh = createServer((q, r) => { let b = ''; q.on('data', d => { b += d; }); q.on('end', () => { seen.push({ m: q.method, b, a: q.headers.authorization }); r.writeHead(status, { 'github-authentication-token-expiration': '2027-12-01 00:00:00 UTC' }); r.end(); }); });
await new Promise(r => gh.listen(0, '127.0.0.1', r));
const key = 'github' + '_pat_' + rnd() + rnd(), DK = `  'data_key' => '${randomBytes(32).toString('hex')}',\n`, on = (k = key, p = gh.address().port) => config(`${DK}  'github_token' => '${k}',\n  'github_test_url' => 'http://127.0.0.1:${p}/',`);
const DIR = join(ROOT, 'sakego-backups'), REV = join(ROOT, 'data', 'db-rev.txt'), ST = join(DIR, 'site.json'), st = () => JSON.parse(readFileSync(ST, 'utf8')), put = x => writeFileSync(ST, JSON.stringify({ ...st(), ...x }));
rmSync(DIR, { recursive: true, force: true }); if (existsSync(REV)) throw new Error('已經有 db-rev.txt，停止測試');
// 不能用同步執行：假的 GitHub 也在這個程式裡
const run = () => new Promise(ok => { const p = spawn('php', ['-d', 'error_reporting=E_ALL', '-d', 'display_errors=stderr', join(ROOT, 'hosting/inc/notify-run.php')]); let o = ''; p.stdout.on('data', d => { o += d; }); p.stderr.on('data', d => { o += 'ERR ' + d; }); p.on('close', c => ok({ c, o })); });
const quiet = async (n, hits) => { const k = seen.length, r = await run(); t(n, r.c === 0 && r.o === '' && seen.length - k === hits, JSON.stringify(r) + (seen.length - k)); };

sql("INSERT INTO areas VALUES (1, 0, 'a', 'a'); INSERT INTO breweries (id, seq, area_id, name, zh) VALUES (1, 0, 1, 'b', '測試酒造'); INSERT INTO brands (id, seq, brewery_id, name, zh) VALUES (101, 0, 1, 'c', '測試銘柄')");
sql(`INSERT INTO rankings (ym, area_id, seq, rank_no, score, brand_id) VALUES ('202612', -1, 0, 1, 1, 101)`); sql("INSERT INTO ranking_areas (ym, area_id, seq) VALUES ('202612', 1, 0)");
config(DK); const srv = await serve();
try {
  const a = new Browser(); await a.go('/manage/'); await a.go('/manage/', { do: 'setup', code: setup, u: 'tester', pw: pass, pw2: pass }); await a.go('/manage/', { do: 'login', u: 'tester', pw: pass });
  const s = secretOf(a); await settle(); await a.go('/manage/', { do: 'otp_bind', code: code(s) }); const P = '/manage/?p=backup';
  await quiet('沒設定金鑰時安靜略過', 0); await a.go(P); t('後台說明還沒設定', a.has('網站自動更新') && a.has('還沒設定') && a.has('儲存後，網站幾小時內自動更新'), a.html);
  await a.go(P, { do: 'gh_now' }); t('沒設定時按鈕有說明', a.has('沒有通知'), a.html);
  on('abc'); await quiet('格式不對視同沒設定', 0);
  on(); await quiet('資料和網站不同就通知', 1); const h = seen.at(-1); t('只要求執行檢查', h.m === 'POST' && h.b === '{"ref":"main"}' && h.a === 'Bearer ' + key, h.m + h.b); await quiet('30 分鐘內不重複通知', 0);
  put({ sent: st().sent - 1801 }); await quiet('過 30 分鐘還沒更新就再通知', 1);
  sql("UPDATE brands SET zh = '改過的銘柄' WHERE id = 101"); await quiet('又改了就立刻再通知', 1);
  // 網站發布完成：寫入相同版本
  const r = await fetch(URL0 + '/manage/export.php?rev=1', { headers: { 'X-Sync-Key': readFileSync(join(ROOT, 'sakego-config.php'), 'utf8').match(/'sync_key' => '(\w+)'/)[1] } }); writeFileSync(REV, (await r.json()).rev); await quiet('網站已是最新就不通知', 0);
  await a.go('/manage/'); t('排程正常時顯示 20 分鐘', a.has('儲存後，網站約 20 分鐘內自動更新'), a.html); await a.go(P); t('後台顯示狀態與到期日', a.has('正常') && a.has('2027-12-01') && a.has('/hosting/inc/notify-run.php') && !a.has(key), a.html);
  put({ run: st().run - 3000 }); await a.go('/manage/'); t('排程停了就不再說 20 分鐘', a.has('網站幾小時內自動更新'), a.html);
  // 失敗
  sql("UPDATE brands SET zh = '再改' WHERE id = 101");
  for (const [c, m] of [[401, '無效或已過期'], [404, '寫入權限'], [500, 'GitHub 回應 500']]) { status = c; const x = await run(); t(`GitHub 回應 ${c} 有說明`, x.c === 1 && x.o.includes(m) && !x.o.includes('ERR') && !x.o.includes(key), x.o); }
  const again = await run(); t('同樣的錯誤只通知一次', again.c === 1 && again.o === '', again.o); await a.go(P); t('後台顯示錯誤', a.has('GitHub 回應 500') && !a.has(key), a.html);
  on(key, 1); const down = await run(); t('連不上 GitHub', down.o.includes('連不上'), down.o); on(); status = 204; await quiet('恢復後再通知', 1); t('錯誤已清除', st().err === '');
  const n = seen.length; await a.go(P); await a.go(P, { do: 'gh_now' }); t('後台可立即通知', seen.length === n + 1 && a.has('已通知 GitHub'), a.html); t('留下操作紀錄', sql("SELECT COUNT(*) FROM audit_log WHERE action = '通知網站更新'") === '1');
  t('狀態檔沒有金鑰', !readFileSync(ST, 'utf8').includes(key)); t('不能從網址執行', (await fetch(URL0 + '/inc/notify-run.php')).status === 404);
  srv.noWarnings();
} finally { srv.stop(); gh.close(); rmSync(DIR, { recursive: true, force: true }); rmSync(REV, { force: true }); }
finish();
