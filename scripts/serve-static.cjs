// 本機／CI 用的靜態伺服器（模擬遠振：找不到的網址回 404.html）。
// 用法：node scripts/serve-static.cjs _site_cpanel / 4173
const http = require('http'), fs = require('fs'), path = require('path');
const [root, base = '/', port = '4173'] = process.argv.slice(2);
const ROOT = path.resolve(root);
const TYPES = { '.html': 'text/html; charset=utf-8', '.js': 'text/javascript', '.css': 'text/css', '.json': 'application/json', '.png': 'image/png', '.jpg': 'image/jpeg', '.xml': 'application/xml', '.txt': 'text/plain; charset=utf-8' };

http.createServer((req, res) => {
  let p;
  try { p = decodeURIComponent(new URL(req.url, 'http://x').pathname); } catch { res.writeHead(400); return res.end('bad request'); }
  if (!p.startsWith(base)) { res.writeHead(404); return res.end('outside base'); }
  // 正規化後再解析，並確認仍在根目錄內（擋掉 ../ 跳出）
  let file = path.resolve(ROOT, '.' + path.posix.normalize('/' + p.slice(base.length)));
  if (file !== ROOT && !file.startsWith(ROOT + path.sep)) { res.writeHead(403); return res.end('forbidden'); }
  if (fs.existsSync(file) && fs.statSync(file).isDirectory()) file = path.join(file, 'index.html');
  if (!fs.existsSync(file)) { res.writeHead(404, { 'content-type': TYPES['.html'] }); return fs.createReadStream(path.join(ROOT, '404.html')).pipe(res); }
  res.writeHead(200, { 'content-type': TYPES[path.extname(file)] || 'application/octet-stream' });
  fs.createReadStream(file).pipe(res);
}).listen(+port);
