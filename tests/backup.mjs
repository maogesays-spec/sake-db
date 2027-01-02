// 每日加密備份測試：真的產生鑰匙、加密、下載、用離線工具解開、匯入全新的空資料庫後逐表比對
import { spawnSync } from 'node:child_process';
import { randomBytes, generateKeyPairSync, createHash } from 'node:crypto';
import { join } from 'node:path';
import { readFileSync, writeFileSync, readdirSync, existsSync, rmSync, statSync, utimesSync } from 'node:fs';
import { ROOT, URL0, sql, setup, pass, config, t, Browser, code, settle, secretOf, serve, finish } from './lib.mjs';

config(`  'data_key' => '${randomBytes(32).toString('hex')}',`);
const DIR = join(ROOT, 'sakego-backups'), files = () => existsSync(DIR) ? readdirSync(DIR).filter(f => f.endsWith('.skbak')).sort() : [];
rmSync(DIR, { recursive: true, force: true });
// 離線解密工具的程式，直接取自網頁
const page = readFileSync(join(ROOT, 'hosting/manage/backup-open.html'), 'utf8'), openBackup = new Function(page.match(/(async function openBackup[\s\S]+?\n\})\n/)[1] + '; return openBackup;')();
const pair = bits => generateKeyPairSync('rsa', { modulusLength: bits, publicKeyEncoding: { type: 'spki', format: 'pem' }, privateKeyEncoding: { type: 'pkcs8', format: 'pem' } });
const run = () => spawnSync('php', ['-d', 'error_reporting=E_ALL', '-d', 'display_errors=stderr', join(ROOT, 'hosting/inc/backup-run.php')], { encoding: 'utf8' });
const mysql = (db, input, args = []) => spawnSync('mysql', ['-uroot', '-proot', ...args, db], { input, encoding: 'utf8', maxBuffer: 1 << 26 });
const fails = async (buf, key) => { try { await openBackup(buf, key); return ''; } catch (e) { return e.message; } };
const wait = () => new Promise(r => setTimeout(r, 1100)); // 檔名以秒計

sql("INSERT INTO areas VALUES (1, 0, 'a', 'a'); INSERT INTO breweries (id, seq, area_id, name, zh) VALUES (1, 0, 1, 'b', '測試酒造'); INSERT INTO brands (id, seq, brewery_id, name, zh) VALUES (101, 0, 1, 'c', '測試銘柄')");
sql(`INSERT INTO rankings (ym, area_id, seq, rank_no, score, brand_id) VALUES ('202612', -1, 0, 1, 0.123456789, 101)`); sql("INSERT INTO ranking_areas (ym, area_id, seq) VALUES ('202612', 1, 0)");
sql(`INSERT INTO shops (seq, review_status, enabled, name, type, city, address, address_key, reviewed_by) VALUES (0, 'approved', 1, '引號''和\\\\斜線；店', '酒舖', '臺北市', 'x', 'x', 'x'), (1, 'pending', 0, '未公開店', '酒舖', '臺北市', 'y', 'y', '')`); sql('INSERT INTO shop_brands (shop_id, brand_id, pos, sponsored) VALUES (1, 101, 0, 1)');

const srv = await serve();
try {
  const a = new Browser(); await a.go('/manage/'); await a.go('/manage/', { do: 'setup', code: setup, u: 'tester', pw: pass, pw2: pass }); await a.go('/manage/', { do: 'login', u: 'tester', pw: pass });
  const s = secretOf(a); await settle(); await a.go('/manage/', { do: 'otp_bind', code: code(s) });
  const P = '/manage/?p=backup', EP = '/manage/backup-files.php', open = () => a.go(P), act = async (d, o = {}) => { await open(); return a.go(P, { do: d, ...o }); }, k = pair(4096), k2 = pair(4096);
  await open(); t('還沒設定時請使用者先建立鑰匙', a.has('產生並下載私鑰') && !a.has('現在備份一次') && !a.has('class="badge"'), a.html);
  t('還沒設定時下載網址不存在', (await fetch(URL0 + EP)).status === 404); const r0 = run(); t('還沒設定時排程會說明', r0.status === 1 && r0.stdout.includes('公鑰'), r0.stdout + r0.stderr);
  await act('bk_now'); t('沒有鑰匙不能備份', a.has('備份失敗') && !files().length, a.html);
  for (const [n, v] of [['空白', ''], ['亂填', 'abc'], ['私鑰', k.privateKey.slice(0, 1900)], ['太短的鑰匙', pair(2048).publicKey]]) { await act('bk_key', { pub: v }); t('不收：' + n, a.has('沒有設定') && !files().length, a.html); }
  await act('bk_key', { pub: k.publicKey }); t('設定鑰匙並做好第一份', a.has('第一份加密備份也做好了') && files().length === 1, a.html);
  t('畫面有排程指令', a.has('/hosting/inc/backup-run.php') && a.has('-q '), a.html); t('主機沒有存私鑰', !readdirSync(DIR).some(f => readFileSync(join(DIR, f)).includes('PRIVATE KEY')));
  t('只有主機帳號能讀', (statSync(join(DIR, files()[0])).mode & 0o77) === 0 && (statSync(DIR).mode & 0o77) === 0);
  // 內容
  const buf = readFileSync(join(DIR, files()[0])); t('檔案裡看不到明文', !buf.includes('未公開店') && !buf.includes('INSERT INTO') && buf.toString('latin1').startsWith('SAKEGO-BACKUP-1\n'));
  const out = Buffer.from(await openBackup(buf, k.privateKey)).toString(); t('私鑰可以解開', out.includes('INSERT INTO `shops`') && out.trimEnd().endsWith('SET FOREIGN_KEY_CHECKS=1;') && !out.includes('INSERT INTO `admin_'));
  t('別的私鑰打不開', (await fails(buf, k2.privateKey)).includes('私鑰')); for (const p of [40, buf.length - 1, buf.length - 200]) { const x = Buffer.from(buf); x[p] ^= 1; t(`改過第 ${p} 個位元組就打不開`, !!(await fails(x, k.privateKey))); }
  t('不完整就打不開', (await fails(Buffer.from(buf.subarray(0, buf.length - 50)), k.privateKey)).includes('不完整')); t('其他檔案有說明', (await fails(Buffer.from('hello'), k.privateKey)).includes('不是'));
  // 還原到全新的空資料庫
  sql('CREATE DATABASE sakego_restore CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'); const im = mysql('sakego_restore', out); t('可匯入全新的空資料庫', im.status === 0, im.stderr);
  const q = (db, x) => mysql(db, x, ['-N']).stdout, names = db => q(db, 'SHOW TABLES').trim().split('\n'), T = names('sakego_ci'); t('資料表齊全', T.length > 25 && names('sakego_restore').join() === T.join(), names('sakego_restore').join());
  const skip = ['admin_users', 'admin_otp', 'admin_recovery', 'login_attempts', 'audit_log', 'form_rate'], diff = T.filter(n => !skip.includes(n) && q('sakego_ci', `SELECT * FROM \`${n}\``) !== q('sakego_restore', `SELECT * FROM \`${n}\``)); t('還原後內容相同', !diff.length, diff.join());
  const clean = x => x.replace(/ AUTO_INCREMENT=\d+/g, '').replace(/DEFINER=\S+ /g, '').replace(/CHARACTER SET utf8mb4 (?=COLLATE)/g, ''), sd = T.filter(n => clean(q('sakego_ci', `SHOW CREATE TABLE \`${n}\``)) !== clean(q('sakego_restore', `SHOW CREATE TABLE \`${n}\``))); t('還原後結構相同', !sd.length, sd.join() + (sd[0] ? ['sakego_ci', 'sakego_restore'].map(d => '\n' + clean(q(d, `SHOW CREATE TABLE \`${sd[0]}\``))).join('') : ''));
  t('管理員帳號沒有放進備份', q('sakego_restore', 'SELECT COUNT(*) FROM admin_users').trim() === '0'); t('公開檢視表可用', q('sakego_restore', 'SELECT COUNT(*) FROM public_shops').trim() === '1');
  const again = mysql('sakego_ci', out); t('也可以匯入原本的資料庫，管理員不受影響', again.status === 0 && sql('SELECT COUNT(*) FROM admin_users') === '1', again.stderr);
  // 排程與保留天數
  const day = n => new Date(Date.now() + 288e5 - n * 864e5).toISOString().slice(0, 10).replaceAll('-', ''); for (const n of [1, 6, 7, 30]) writeFileSync(join(DIR, `sakego-${day(n)}-032000.skbak`), 'x'); writeFileSync(join(DIR, '我的檔案.txt'), 'x');
  await wait(); const r1 = run(); t('排程成功時沒有輸出', r1.status === 0 && r1.stdout === '' && r1.stderr === '', r1.stdout + r1.stderr);
  t('只保留 7 天', files().some(f => f.includes(day(6))) && !files().some(f => f.includes(day(7)) || f.includes(day(30))) && files().length === 4, files().join()); t('不刪其他檔案', existsSync(join(DIR, '我的檔案.txt')));
  // 電腦自動取回
  t('沒產生連線檔時不能下載', (await fetch(URL0 + EP)).status === 404); await act('bk_link'); const [url, key] = a.html.trim().split(/\r?\n/); t('連線檔格式', url === 'https://127.0.0.1:8099' + EP && /^[0-9a-f]{64}$/.test(key), url); t('主機只存金鑰的雜湊', !readFileSync(join(DIR, 'state.json'), 'utf8').includes(key));
  const get = (x = '', kk = key, o = {}) => fetch(URL0 + EP + x, { ...o, headers: { 'X-Backup-Key': kk } }); t('沒帶金鑰', (await fetch(URL0 + EP)).status === 401); t('金鑰錯誤', (await get('', '0'.repeat(64))).status === 401); t('只能讀', (await get('', key, { method: 'POST' })).status === 405);
  const list = (await (await get()).json()).files; t('清單正確', list.map(f => f.name).sort().join() === files().join(), JSON.stringify(list)); const one = Buffer.from(await (await get('?f=' + list[0].name)).arrayBuffer()); t('下載內容相符', one.length === list[0].size && createHash('sha256').update(one).digest('hex') === list[0].sha256);
  for (const f of ['state.json', '../sakego-config.php', '我的檔案.txt', 'sakego-20200101-000000.skbak', '']) t('不能下載：' + (f || '空白'), (await get('?f=' + encodeURIComponent(f))).status === 404); t('參數型別錯誤', (await get('?f[]=x')).status === 404);
  await open(); t('畫面顯示電腦上次來取的時間', !a.has('上次來取備份：還沒有'), a.html); await act('bk_link'); t('重新產生後舊金鑰失效', (await get()).status === 401);
  await act('bk_get', { f: list[0].name }); t('後台可下載加密檔', a.headers.get('content-disposition')?.includes(list[0].name) && a.html.startsWith('SAKEGO-BACKUP-1'), a.html); await act('bk_get', { f: 'state.json' }); t('後台也不能下載其他檔案', a.has('沒有執行任何動作'), a.html);
  // 提醒
  const old = new Date(Date.now() - 3 * 864e5); for (const f of files()) utimesSync(join(DIR, f), old, old); const st = JSON.parse(readFileSync(join(DIR, 'state.json'), 'utf8')); writeFileSync(join(DIR, 'state.json'), JSON.stringify({ ...st, pub_at: st.pub_at - 3 * 86400 }));
  await a.go('/manage/'); t('太久沒備份會提醒', a.has('備份與匯出 <span class="badge">!</span>'), a.html); await open(); t('提醒內容', a.has('超過 48 小時'), a.html);
  // 失敗時保留舊檔並留下紀錄
  const n0 = files().length; sql('RENAME TABLE awards TO awards_x'); const r2 = run(); sql('RENAME TABLE awards_x TO awards'); t('失敗會說明，不洩漏細節', r2.status === 1 && r2.stdout.includes('產生備份失敗') && !r2.stdout.includes('awards') && r2.stderr === '', r2.stdout + r2.stderr); t('失敗時舊檔還在', files().length === n0); await open(); t('畫面顯示上次失敗', a.has('上一次備份失敗'), a.html);
  await act('bk_now'); t('再次備份成功後提醒消失', a.has('加密備份完成') && !a.has('上一次備份失敗') && !a.has('class="badge"'), a.html);
  // 更換鑰匙
  await act('bk_key', { pub: k.publicKey }); t('同一組鑰匙不重設', a.has('沒有變動'), a.html); await wait(); await act('bk_key', { pub: k2.publicKey }); const nb = readFileSync(join(DIR, files().at(-1))); t('新備份用新私鑰', (await fails(nb, k2.privateKey)) === '' && (await fails(nb, k.privateKey)) !== '', a.html);
  t('都有操作紀錄', sql("SELECT COUNT(DISTINCT action) FROM audit_log WHERE action IN ('設定備份鑰匙', '手動加密備份', '產生備份連線檔')") === '3');
  t('排程程式不能從網址執行', (await fetch(URL0 + '/inc/backup-run.php')).status === 404); const g = new Browser(); await g.go(P); t('沒登入看不到', !g.has('skbak') && !g.has('backup-run'), g.html);
  await act('dl_backup'); t('手動下載照舊', a.has('INSERT INTO `shops`') && !a.has('INSERT INTO `admin_'), a.html); await act('dl_site'); t('網站資料照舊', a.html.startsWith('{'), a.html);
  srv.noWarnings();
} finally { srv.stop(); rmSync(DIR, { recursive: true, force: true }); }
finish();
