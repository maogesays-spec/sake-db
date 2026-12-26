// 後台整套測試：真的開 PHP 伺服器、連 MySQL，像瀏覽器一樣登入和儲存。所有密碼、金鑰都是當場亂數產生
import { spawn, execFileSync, spawnSync } from 'node:child_process';
import { createHmac, randomBytes } from 'node:crypto';
import { writeFileSync, existsSync, symlinkSync, rmSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { join, dirname } from 'node:path';
const ROOT = join(dirname(fileURLToPath(import.meta.url)), '..'), PORT = 8099, URL0 = `http://127.0.0.1:${PORT}`;
const sql = q => execFileSync('mysql', ['-uroot', '-proot', '-N', 'sakego_ci', '-e', q], { encoding: 'utf8', stdio: ['ignore', 'pipe', 'ignore'] }).trim();
const DB = 'root', fails = [], rnd = () => randomBytes(16).toString('hex'), setup = rnd(), pass = rnd(), sync = rnd() + rnd(), CFG = join(ROOT, 'sakego-config.php');
if (existsSync(CFG)) throw new Error('已經有設定檔，停止測試');
const config = extra => writeFileSync(CFG, `<?php\nreturn [\n  'db_host' => '127.0.0.1',\n  'db_name' => 'sakego_ci',\n  'db_user' => 'root',\n  'db_pass' => '${DB}',\n  'setup_code' => '${setup}',\n  'sync_key' => '${sync}',\n${extra}\n];\n`);
let bad = 0; const t = (n, ok, info = '') => { console.log((ok ? 'ok   ' : 'FAIL ') + n + (ok ? '' : ' ' + String(info).slice(0, 400))); if (!ok) { bad++; fails.push(n); } };

class Browser {
  jar = new Map(); html = ''; status = 0;
  async go(path, form) {
    let body, method = 'GET';
    if (form) { method = 'POST'; body = new URLSearchParams({ csrf: this.csrf(), ...form }); }
    for (let i = 0; i < 5; i++) {
      const r = await fetch(URL0 + path, { method, body, redirect: 'manual', headers: { cookie: [...this.jar].map(x => x.join('=')).join('; ') } });
      for (const c of r.headers.getSetCookie()) { const [k, v] = c.split(';')[0].split('='); this.jar.set(k, v); }
      this.status = r.status; this.headers = r.headers;
      if (r.status !== 303) { this.html = await r.text(); return this; }
      path = r.headers.get('location'); method = 'GET'; body = undefined;
    }
    throw new Error('轉址太多次');
  }
  csrf() { return this.html.match(/name="csrf" value="([0-9a-f]+)"/)?.[1] ?? ''; }
  has(s) { return this.html.includes(s); }
  title() { return this.html.match(/<h1>(.*?)<\/h1>/)?.[1] ?? ''; }
}
const b32 = s => { let bits = ''; for (const c of s) bits += (c >= 'A' ? c.charCodeAt(0) - 65 : +c + 24).toString(2).padStart(5, '0'); return Buffer.from(bits.match(/.{8}/g).map(x => parseInt(x, 2))); };
const code = (secret, d = 0) => { const m = Buffer.alloc(8); m.writeBigUInt64BE(BigInt(Math.floor(Date.now() / 30000) + d)); const h = createHmac('sha1', secret).update(m).digest(), o = h[19] & 15; return String((h.readUInt32BE(o) & 0x7fffffff) % 1e6).padStart(6, '0'); };
const wrong = secret => { const ok = [-2, -1, 0, 1, 2].map(d => code(secret, d)); let c = '000000'; while (ok.includes(c)) c = String(+c + 1).padStart(6, '0'); return c; };
const settle = async () => { const left = 30 - (Date.now() / 1000) % 30; if (left < 6) await new Promise(r => setTimeout(r, (left + 0.5) * 1000)); }; // 避開換號的瞬間
const login = async () => { const b = new Browser(); await b.go('/manage/'); return b.go('/manage/', { do: 'login', u: 'tester', pw: pass }); };
const secretOf = b => b32(b.html.match(/secret=([A-Z2-7]+)/)[1]), codesOf = b => [...b.html.matchAll(/<li><code>([A-Z2-9]{5}-[A-Z2-9]{5})</g)].map(m => m[1]);
const fresh = () => sql("UPDATE admin_otp SET last_step = 0; DELETE FROM login_attempts");

config('');
const link = join(ROOT, 'hosting', 'data'); if (!existsSync(link)) symlinkSync(join(ROOT, 'data'), link);
let log = ''; const php = spawn('php', ['-d', 'error_reporting=E_ALL', '-d', 'log_errors=1', '-d', 'opcache.enable=0', '-S', `127.0.0.1:${PORT}`, '-t', join(ROOT, 'hosting')], { stdio: ['ignore', 'ignore', 'pipe'] });
php.stderr.on('data', d => { log += d; });
try {
  for (let i = 0; i < 50; i++) { try { await fetch(URL0 + '/manage/admin.css'); break; } catch { await new Promise(r => setTimeout(r, 100)); } }
  // 1. 還沒設定金鑰：照舊只用密碼
  let a = new Browser(); await a.go('/manage/'); t('空資料庫會要求建立管理員', a.title() === '建立管理員', a.html);
  await a.go('/manage/', { do: 'setup', code: setup, u: 'tester', pw: pass, pw2: pass }); t('建立管理員', a.title() === '登入', a.html);
  await a.go('/manage/', { do: 'login', u: 'tester', pw: 'x' }); t('密碼錯誤擋下', a.has('帳號或密碼不正確'), a.html);
  await a.go('/manage/', { do: 'login', u: 'tester', pw: pass }); t('沒有金鑰時可用密碼登入', a.title() === '店家審核', a.html); t('提醒還沒啟用驗證碼', a.has('尚未啟用手機驗證碼'), a.html);
  await a.go('/manage/?p=security'); const line = a.html.match(/<code>\s*(&#039;data_key&#039;.*?,)<\/code>/)?.[1].replaceAll('&#039;', "'").replace('=&gt;', '=>'); t('畫面提供金鑰設定行', /^'data_key' => '[0-9a-f]{64}',$/.test(line || ''), a.html);
  // 2. 三個設定頁：打開、儲存
  await a.go('/manage/?p=ads'); t('廣告頁可開', a.title() === '廣告' && a.has('刊登洽詢'), a.html);
  await a.go('/manage/?p=ads', { do: 'ad_contact', ver: a.html.match(/name="ver" value="(\w+)"/)[1], email: 'a@example.com', phone: '', url: '' }); t('廣告洽詢可儲存', a.has('已儲存') && a.has('a@example.com'), a.html);
  await a.go('/manage/?p=ads&s=banner&i=new'); await a.go('/manage/?p=ads&s=banner&i=new', { do: 'ad_save', ver: a.html.match(/name="ver" value="(\w+)"/)[1], enabled: 'on', advertiser: '測試商', title: '測試標題', href: 'https://example.com/', image: '', pos: '1' }); t('廣告可新增', a.has('已儲存') && a.has('測試商'), a.html);
  await a.go('/manage/?p=plans'); t('店家方案頁可開', a.title() === '店家版位方案與價格' && a.has('精選店家'), a.html);
  { const f = new URLSearchParams(); f.set('csrf', a.csrf()); f.set('do', 'plans_save'); f.set('boostKm', '5'); f.set('note', ''); for (const [k, v] of [['tier', '推薦'], ['name', '測試方案'], ['price', ''], ['period', '月'], ['features', 'a\nb']]) f.append(k + '[]', v);
    const r = await fetch(URL0 + '/manage/?p=plans', { method: 'POST', body: f, redirect: 'manual', headers: { cookie: [...a.jar].map(x => x.join('=')).join('; ') } }); await a.go('/manage/?p=plans'); t('店家方案可儲存', r.status === 303 && a.has('已儲存') && a.has('測試方案'), a.html); }
  await a.go('/manage/?p=site'); t('網站設定頁可開', a.title().includes('網站設定'), a.html);
  { const f = {}; for (const m of a.html.matchAll(/<input(?![^>]*type="(?:hidden|file)")[^>]*>/g)) { const n = m[0].match(/name="([^"]+)"/)?.[1]; if (n && (!/type="checkbox"/.test(m[0]) || / checked/.test(m[0]))) f[n] = (m[0].match(/value="([^"]*)"/)?.[1] ?? 'on').replaceAll('&amp;', '&'); }
    const v = [...a.html.matchAll(/<button name="do" value="([^"]+)"/g)].map(m => m[1]).filter(x => x !== 'logout').at(-1); await a.go('/manage/?p=site', { ...f, do: v }); t('網站設定原樣可儲存', a.has('已儲存'), a.html); }
  // 3. 放入金鑰：馬上要求綁定
  config('  ' + line); const u = spawnSync('php', [join(ROOT, 'tests', 'unit.php')], { encoding: 'utf8' }); console.log(u.stdout + u.stderr); t('加密與驗證碼單元測試', u.status === 0);
  await a.go('/manage/?p=backup'); t('已登入的人也要先綁定', a.title() === '綁定手機驗證碼', a.html);
  for (const p of ['?p=log', '?p=ads', '?p=security', '?shop=1']) { await a.go('/manage/' + p); t('綁定前不能開 ' + p, a.title() === '綁定手機驗證碼', a.html); }
  await a.go('/manage/?p=backup', { do: 'dl_backup' }); t('綁定前不能下載備份', a.title() === '綁定手機驗證碼' && !a.has('INSERT INTO'), a.html);
  let s = secretOf(a); await a.go('/manage/', { do: 'otp_bind', code: wrong(s) }); t('數字錯誤不會綁定', a.has('數字不正確') && sql('SELECT COUNT(*) FROM admin_otp') === '0', a.html); t('重試時金鑰不變', secretOf(a).equals(s));
  await settle(); const first = code(s); await a.go('/manage/', { do: 'otp_bind', code: first }); let rc = codesOf(a); t('綁定成功並顯示 10 組備援碼', rc.length === 10 && new Set(rc).size === 10, a.html); t('備援碼頁不留快取', (a.headers.get('cache-control') || '').includes('no-store'), a.headers.get('cache-control'));
  await a.go('/manage/'); t('綁定後進入後台', a.title() === '店家審核' && !a.has('尚未啟用'), a.html);
  t('資料庫沒有密鑰和備援碼原文', /^v1:/.test(sql('SELECT secret_enc FROM admin_otp')) && sql("SELECT COUNT(*) FROM admin_recovery WHERE code_hash LIKE '$2y$%'") === '10');
  // 4. 重新登入
  let b = await login(); t('密碼之後要驗證碼', b.title() === '輸入驗證碼', b.html);
  for (const p of ['?p=log', '?p=ads', '?p=security', '?shop=1']) { await b.go('/manage/' + p); t('驗證前不能開 ' + p, b.title() === '輸入驗證碼', b.html); }
  await b.go('/manage/?p=backup', { do: 'dl_backup' }); t('驗證前不能下載備份', b.title() === '輸入驗證碼' && !b.has('INSERT INTO'), b.html);
  await b.go('/manage/', { do: 'otp_bind', code: first }); t('驗證前不能改綁', b.title() === '輸入驗證碼', b.html);
  await b.go('/manage/', { do: 'otp', code: first }); t('用過的驗證碼不能再用', b.has('驗證碼不正確'), b.html);
  await settle(); await b.go('/manage/', { do: 'otp', code: code(s, 1) }); t('新的驗證碼可登入', b.title() === '店家審核', b.html);
  b = await login(); await b.go('/manage/', { do: 'otp', code: rc[0].toLowerCase() }); t('備援碼可登入', b.title() === '店家審核' && b.has('還剩 9 組'), b.html);
  b = await login(); await b.go('/manage/', { do: 'otp', code: rc[0] }); t('備援碼不能重用', b.title() === '輸入驗證碼', b.html);
  // 5. 鎖定
  fresh(); b = await login(); for (let i = 0; i < 5; i++) await b.go('/manage/', { do: 'otp', code: wrong(s) }); t('連錯 5 次鎖定', b.has('15 分鐘後再試'), b.html);
  await settle(); await b.go('/manage/', { do: 'otp', code: code(s) }); t('鎖定時正確的碼也不行', b.has('15 分鐘後再試'), b.html); b = await login(); await b.go('/manage/', { do: 'otp', code: rc[1] }); t('重新登入仍然鎖定，備援碼也不行', b.has('15 分鐘後再試'), b.html);
  sql("UPDATE login_attempts SET at = at - INTERVAL 16 MINUTE"); await b.go('/manage/', { do: 'otp', code: rc[1] }); t('15 分鐘後解除', b.title() === '店家審核', b.html);
  // 6. 換備援碼、換手機
  fresh(); await settle(); await b.go('/manage/?p=security'); await b.go('/manage/?p=security', { do: 'otp_codes', code: code(s) }); const rc2 = codesOf(b); t('重新產生備援碼', rc2.length === 10 && !rc2.includes(rc[2]), b.html);
  let c = await login(); await c.go('/manage/', { do: 'otp', code: rc[2] }); t('舊備援碼失效', c.title() === '輸入驗證碼', c.html);
  fresh(); await settle(); await b.go('/manage/?p=security'); await b.go('/manage/?p=security', { do: 'otp_rebind', code: wrong(s) }); t('驗證碼錯誤不能換手機', b.title() === '登入安全' && b.has('驗證碼不正確'), b.html);
  await b.go('/manage/?p=security', { do: 'otp_rebind', code: code(s) }); t('換手機出現新 QR code', b.title() === '綁定手機驗證碼', b.html); const s2 = secretOf(b); t('新密鑰不同', !s2.equals(s));
  fresh(); await settle(); c = await login(); await c.go('/manage/', { do: 'otp', code: code(s) }); t('新手機完成前，舊手機仍可用', c.title() === '店家審核', c.html);
  await settle(); await b.go('/manage/?p=security', { do: 'otp_bind', code: code(s2) }); t('新手機綁定成功', codesOf(b).length === 10, b.html);
  fresh(); await settle(); c = await login(); await c.go('/manage/', { do: 'otp', code: code(s) }); t('舊手機失效', c.title() === '輸入驗證碼', c.html); await c.go('/manage/', { do: 'otp', code: code(s2) }); t('新手機可登入', c.title() === '店家審核', c.html);
  // 7. 備份、紀錄、金鑰遺失
  await c.go('/manage/?p=log'); t('操作紀錄有登入資料', ['綁定驗證碼', '驗證碼錯誤', '使用備援碼', '驗證碼鎖定 15 分鐘', '密碼錯誤', '登入'].every(x => c.has(x)), c.html);
  t('操作紀錄沒有密鑰', !c.has(rc[0]) && !c.has(pass));
  await c.go('/manage/?p=backup'); await c.go('/manage/?p=backup', { do: 'dl_backup' }); t('備份可下載，不含登入密鑰', c.has('INSERT INTO `audit_log`') && !c.has('admin_otp') && !c.has('admin_recovery') && !c.has('password_hash'), c.html);
  config(''); c = await login(); t('金鑰不見時不會退回只用密碼', c.status === 503 && c.has('data_key'), c.html);
  config(`  'data_key' => '${randomBytes(32).toString('hex')}',`); fresh(); c = await login(); await c.go('/manage/', { do: 'otp', code: code(s2) }); t('換成別的金鑰不能登入', c.status === 503, c.html);
  config('  ' + line); fresh(); await settle(); c = await login(); await c.go('/manage/', { do: 'otp', code: code(s2) }); t('放回原金鑰就恢復', c.title() === '店家審核', c.html);
  const no = await fetch(URL0 + '/manage/export.php?rev=1'); t('沒有同步金鑰不能匯出', no.status === 401);
  const warn = log.split('\n').filter(l => /PHP (Warning|Notice|Deprecated|Fatal|Parse)|Uncaught/.test(l)); t('PHP 沒有任何警告', !warn.length, warn.slice(0, 5).join('\n'));
} finally { php.kill(); rmSync(CFG, { force: true }); }
console.log(bad ? `\n${bad} 項失敗：${fails.join('、')}` : '\n全部通過'); process.exit(bad ? 1 : 0);
