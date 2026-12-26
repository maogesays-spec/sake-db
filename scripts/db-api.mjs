// 連到新後台的自動更新網址。金鑰只放在 GitHub Secrets，不會印出來
const URL_ = process.env.SAKEGO_DB_URL || '', KEY = process.env.SAKEGO_SYNC_KEY || '', WAIT = Number(process.env.SAKEGO_RETRY_MS || 5000);
export async function call(path, body) {
  const base = new URL(URL_), local = base.hostname === '127.0.0.1';
  if ((base.protocol !== 'https:' && !local) || !base.pathname.endsWith('/')) throw new Error('SAKEGO_DB_URL 必須是 https 網址，並以 / 結尾');
  if (KEY.length < 32) throw new Error('SAKEGO_SYNC_KEY 至少 32 個字');
  for (let i = 1; ; i++) {
    let why;
    try {
      const r = await fetch(new URL(path, base), { method: body ? 'POST' : 'GET', body, redirect: 'error', headers: { 'X-Sync-Key': KEY, 'User-Agent': 'Mozilla/5.0 (sakego-sync)', ...(body && { 'Content-Type': 'application/json' }) }, signal: AbortSignal.timeout(90000) });
      if (r.ok) return r;
      const t = (await r.text()).slice(0, 300);
      if (r.status === 422) { let m = ''; try { m = JSON.parse(t).error; } catch { /* 不是 JSON */ } throw Object.assign(new Error('資料檢查沒過，資料庫沒有變動：' + m), { stop: true }); }
      if (r.status < 500) throw Object.assign(new Error(`${path.split('?')[0]} 回應 ${r.status}` + ({ 401: '（金鑰不對）', 403: '（可能被主機或 Cloudflare 擋下）', 404: '（網址不對，或主機還沒設定 sync_key）' }[r.status] || '')), { stop: true });
      why = 'HTTP ' + r.status;
    } catch (e) { if (e.stop) throw e; why = e.name === 'TimeoutError' ? '逾時' : e.message; }
    if (i === 3) throw new Error(`${path.split('?')[0]} 連線失敗：${why}`);
    console.log(`${why}，稍後重試`); await new Promise(f => setTimeout(f, WAIT * i));
  }
}
