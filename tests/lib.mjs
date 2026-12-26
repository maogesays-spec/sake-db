// 測試共用工具：真的開 PHP 伺服器、連 MySQL，像瀏覽器一樣登入和操作。所有密碼、金鑰都是當場亂數產生
import { spawn, execFileSync } from 'node:child_process';
import { createHmac, randomBytes } from 'node:crypto';
import { writeFileSync, existsSync, symlinkSync, rmSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { join, dirname } from 'node:path';
export const ROOT = join(dirname(fileURLToPath(import.meta.url)), '..'), PORT = 8099, URL0 = `http://127.0.0.1:${PORT}`;
export const sql = q => execFileSync('mysql', ['-uroot', '-proot', '-N', 'sakego_ci', '-e', q], { encoding: 'utf8', stdio: ['ignore', 'pipe', 'ignore'] }).trim();
const DB = 'root', fails = [];
export const rnd = () => randomBytes(16).toString('hex'), setup = rnd(), pass = rnd(), sync = rnd() + rnd(), CFG = join(ROOT, 'sakego-config.php');
if (existsSync(CFG)) throw new Error('已經有設定檔，停止測試');
export const config = extra => writeFileSync(CFG, `<?php\nreturn [\n  'db_host' => '127.0.0.1',\n  'db_name' => 'sakego_ci',\n  'db_user' => 'root',\n  'db_pass' => '${DB}',\n  'setup_code' => '${setup}',\n  'sync_key' => '${sync}',\n${extra}\n];\n`);
let bad = 0; export const t = (n, ok, info = '') => { console.log((ok ? 'ok   ' : 'FAIL ') + n + (ok ? '' : ' ' + String(info).slice(0, 400))); if (!ok) { bad++; fails.push(n); } };

export class Browser {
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
export const code = (secret, d = 0) => { const m = Buffer.alloc(8); m.writeBigUInt64BE(BigInt(Math.floor(Date.now() / 30000) + d)); const h = createHmac('sha1', secret).update(m).digest(), o = h[19] & 15; return String((h.readUInt32BE(o) & 0x7fffffff) % 1e6).padStart(6, '0'); };
export const wrong = secret => { const ok = [-2, -1, 0, 1, 2].map(d => code(secret, d)); let c = '000000'; while (ok.includes(c)) c = String(+c + 1).padStart(6, '0'); return c; };
export const settle = async () => { const left = 30 - (Date.now() / 1000) % 30; if (left < 6) await new Promise(r => setTimeout(r, (left + 0.5) * 1000)); }; // 避開換號的瞬間
export const login = async () => { const b = new Browser(); await b.go('/manage/'); return b.go('/manage/', { do: 'login', u: 'tester', pw: pass }); };
export const secretOf = b => b32(b.html.match(/secret=([A-Z2-7]+)/)[1]), codesOf = b => [...b.html.matchAll(/<li><code>([A-Z2-9]{5}-[A-Z2-9]{5})</g)].map(m => m[1]);
export const fresh = () => sql("UPDATE admin_otp SET last_step = 0; DELETE FROM login_attempts");
export async function serve(extra = []) {
  const link = join(ROOT, 'hosting', 'data'); if (!existsSync(link)) symlinkSync(join(ROOT, 'data'), link);
  let log = ''; const php = spawn('php', ['-d', 'error_reporting=E_ALL', '-d', 'log_errors=1', '-d', 'opcache.enable=0', ...extra, '-S', `127.0.0.1:${PORT}`, '-t', join(ROOT, 'hosting')], { stdio: ['ignore', 'ignore', 'pipe'] });
  php.stderr.on('data', d => { log += d; });
  for (let i = 0; i < 50; i++) { try { await fetch(URL0 + '/manage/admin.css'); break; } catch { await new Promise(r => setTimeout(r, 100)); } }
  return { stop: () => { php.kill(); rmSync(CFG, { force: true }); }, log: () => log, noWarnings: () => { const w = log.split('\n').filter(l => /PHP (Warning|Notice|Deprecated|Fatal|Parse)|Uncaught/.test(l)); t('PHP 沒有任何警告', !w.length, w.slice(0, 5).join('\n')); } };
}
export function finish() { console.log(bad ? `\n${bad} 項失敗：${fails.join('、')}` : '\n全部通過'); process.exit(bad ? 1 : 0); }
