// 備份鑰匙：在這台電腦的瀏覽器裡產生。私鑰只存成檔案，不會送到主機；送出的只有公鑰
const $ = id => document.getElementById(id), S = crypto.subtle, RSA = { name: 'RSA-OAEP', hash: 'SHA-1' };
const b64 = b => btoa(String.fromCharCode(...new Uint8Array(b))), pem = (t, b) => `-----BEGIN ${t}-----\n${b64(b).match(/.{1,64}/g).join('\n')}\n-----END ${t}-----\n`;
const unpem = (t, s) => Uint8Array.from(atob(s.match(new RegExp(`-----BEGIN ${t}-----([\\s\\S]+?)-----END ${t}-----`))[1].replace(/\s/g, '')), c => c.charCodeAt(0));
const say = (m, bad) => { const p = $('bk-msg'); p.textContent = m; p.className = 'msg' + (bad ? ' bad' : ''); p.hidden = false; };
$('bk-make')?.addEventListener('click', async e => {
  e.target.disabled = true; say('產生中，請稍候…');
  try {
    const k = await S.generateKey({ ...RSA, modulusLength: 4096, publicExponent: new Uint8Array([1, 0, 1]) }, true, ['encrypt', 'decrypt']);
    const a = document.createElement('a'), d = new Date(Date.now() + 288e5).toISOString().slice(0, 10);
    a.href = URL.createObjectURL(new Blob([pem('PRIVATE KEY', await S.exportKey('pkcs8', k.privateKey))])); a.download = `杉玉錄備份私鑰_${d}.pem`; a.click(); setTimeout(() => URL.revokeObjectURL(a.href), 60000);
    say('私鑰已下載。請先把檔案收好，再到第 2 步選這個檔案。');
  } catch { say('產生失敗，請改用最新版的 Chrome 或 Edge。', true); }
  e.target.disabled = false;
});
$('bk-file')?.addEventListener('change', async e => {
  $('bk-pub').value = ''; $('bk-save').disabled = true; const f = e.target.files[0]; if (!f) return;
  try {
    const j = await S.exportKey('jwk', await S.importKey('pkcs8', unpem('PRIVATE KEY', await f.text()), RSA, true, ['decrypt']));
    $('bk-pub').value = pem('PUBLIC KEY', await S.exportKey('spki', await S.importKey('jwk', { kty: 'RSA', n: j.n, e: j.e }, RSA, true, ['encrypt'])));
    $('bk-save').disabled = false; say('檔案正確。請按「開始使用這組鑰匙」。');
  } catch { say('這不是備份私鑰檔案，請選第 1 步下載的 .pem 檔。', true); }
});