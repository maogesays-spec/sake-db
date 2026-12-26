// 比對「資料庫」與「已發布網站」的版本；不同就啟動 deploy.yml 重新產生網站
import { call } from './db-api.mjs';
const { SAKEGO_DB_URL, SAKEGO_SYNC_KEY, GH_TOKEN, GH_REPO, GH_API = 'https://api.github.com', SITE_URL = 'https://www.sakego.com.tw/' } = process.env;
const done = m => { console.log(m); process.exit(0); };
if (!SAKEGO_DB_URL || !SAKEGO_SYNC_KEY) done('尚未啟用資料庫，略過');
let want;
try { want = (await (await call('export.php?rev=1')).json()).rev; } catch (e) { done('::warning::讀不到資料庫版本，網站維持現狀：' + e.message); }
if (!/^[0-9a-f]{64}$/.test(want || '')) done('::warning::資料庫版本格式不對，網站維持現狀');
let have = '';
try {
  const r = await fetch(`${SITE_URL}data/db-rev.txt?x=${Date.now()}`, { headers: { 'User-Agent': 'Mozilla/5.0' }, signal: AbortSignal.timeout(30000) });
  if (r.ok) have = (await r.text()).trim(); else if (r.status !== 404) done(`::warning::讀不到網站版本（${r.status}），下次再試`);
} catch { done('::warning::連不上網站，下次再試'); }
if (want === have) done('沒有變動');
const gh = async (path, body) => {
  const r = await fetch(`${GH_API}/repos/${GH_REPO}/actions/workflows/deploy.yml/${path}`, { method: body ? 'POST' : 'GET', body: body && JSON.stringify(body), headers: { Authorization: 'Bearer ' + GH_TOKEN, Accept: 'application/vnd.github+json', 'User-Agent': 'sakego-watch' }, signal: AbortSignal.timeout(30000) });
  if (!r.ok) throw new Error(`GitHub 回應 ${r.status}`);
  return r;
};
const last = (await (await gh('runs?per_page=1')).json()).workflow_runs?.[0];
if (last && last.status !== 'completed') done('正在發布，下次再檢查');
if (last?.conclusion === 'failure' && Date.now() - Date.parse(last.updated_at) < 6 * 3600e3) done('::warning::上次發布失敗，6 小時後再試；請到 Actions 查看原因');
await gh('dispatches', { ref: 'main' });
console.log('資料有變動，已開始重新產生網站');
