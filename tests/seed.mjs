// 一次性寫入（manage/seed.php）：要金鑰、每項只套用一次、人工介紹只寫空白的、照片投稿開關、留操作紀錄
import { sql, sync, config, t, URL0, serve, finish } from './lib.mjs';
config('');
sql("INSERT INTO areas VALUES (29, 0, '奈良県', '奈良縣'), (5, 1, '秋田県', '秋田縣')");
sql("INSERT INTO breweries (id, seq, area_id, name, zh) VALUES (1, 0, 29, '油長酒造', '油長酒造'), (2, 1, 5, '齋彌酒造店', '齋彌酒造店')");
sql("INSERT INTO brands (id, seq, brewery_id, name, zh) VALUES (792, 0, 1, '風の森', '風之森'), (73, 1, 2, '雪の茅舎', '雪之茅舍'), (4195, 2, 2, '二兎', '二兎')");
sql("INSERT INTO brand_extras (brand_id, seq, description) VALUES (73, 0, ''), (4195, 1, '已經寫好的介紹')");
sql("INSERT INTO sakes (id, seq, brand_id, name, notes, status) VALUES ('000792-001', 0, 792, 'A', '', 'live'), ('000792-002', 1, 792, 'B', '', 'pending')");
sql(`CREATE TABLE IF NOT EXISTS settings (k VARCHAR(50) NOT NULL PRIMARY KEY, v MEDIUMTEXT NOT NULL, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP)`);
sql(`INSERT INTO settings (k, v) VALUES ('label_ai', '{"on":true,"daily":50,"perUser":5,"share":false}')`);
const post = (key = sync) => fetch(URL0 + '/manage/seed.php', { method: 'POST', headers: { 'X-Sync-Key': key, 'Content-Type': 'application/json' }, body: '{}' });
const srv = await serve();
try {
  t('金鑰不對不能寫', (await post('x'.repeat(40))).status === 401 && sql('SELECT COUNT(*) FROM brand_extras') === '2');
  t('只接受 POST', (await fetch(URL0 + '/manage/seed.php', { headers: { 'X-Sync-Key': sync } })).status === 405);
  let r = await post(); const j = await r.json(); const s = j.seeds?.[0] || {};
  t('套用', r.status === 200 && j.result === 'ok', JSON.stringify(j));
  t('空白的寫入（沒有資料列的新建、空字串的補上）', sql("SELECT LEFT(description, 14) FROM brand_extras WHERE brand_id = 792") === '風の森是位於奈良縣的油長酒造' && sql("SELECT LEFT(description, 5) FROM brand_extras WHERE brand_id = 73") === '雪の茅舎是', sql('SELECT brand_id, LEFT(description, 20) FROM brand_extras'));
  t('已經有介紹的不覆蓋', sql("SELECT description FROM brand_extras WHERE brand_id = 4195") === '已經寫好的介紹' && s.brand_extras?.[4195] === '已經有人工介紹，沒有覆蓋');
  t('銘柄不存在就不寫', s.brand_extras?.[43968] === '銘柄不存在，沒有寫入' && sql('SELECT COUNT(*) FROM brand_extras WHERE brand_id = 43968') === '0');
  t('回報酒款數', s.sakes?.[792]?.live === 1 && s.sakes[792].all === 2, JSON.stringify(s.sakes));
  t('照片投稿開關打開、其他設定不動', JSON.parse(sql("SELECT v FROM settings WHERE k = 'label_ai'")).share === true && JSON.parse(sql("SELECT v FROM settings WHERE k = 'label_ai'")).daily === 50 && s.label_share?.was === false && s.label_share?.label_on === true, JSON.stringify(s.label_share));
  t('操作紀錄', sql("SELECT COUNT(*) FROM audit_log WHERE username = '部署代寫'") === '3');
  // 後台之後關掉開關、清掉介紹，再部署也不會被寫回來
  sql(`UPDATE settings SET v = '{"on":true,"share":false}' WHERE k = 'label_ai'`); sql("UPDATE brand_extras SET description = '' WHERE brand_id = 792");
  r = await post(); const j2 = await r.json();
  t('每項只套用一次', j2.seeds?.[0]?.skipped?.startsWith('已經套用過') && JSON.parse(sql("SELECT v FROM settings WHERE k = 'label_ai'")).share === false && sql("SELECT description FROM brand_extras WHERE brand_id = 792") === '', JSON.stringify(j2));
  t('沒有 PHP 警告', !/PHP (Warning|Notice|Fatal|Deprecated)|Uncaught/.test(srv.log()), srv.log().split('\n').filter(l => /PHP/.test(l)).slice(0, 5).join('\n'));
} finally { srv.stop(); }
finish();
