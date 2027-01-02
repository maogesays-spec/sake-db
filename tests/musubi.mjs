// 酒結び開放資料匯入：只匯對得上銘柄的、對不上的列出來、預覽後確認才匯入、不重複、不蓋掉後台修改、出處與欄位
import { createServer } from 'node:http';
import { randomBytes } from 'node:crypto';
import { sql, setup, pass, config, t, Browser, code, settle, secretOf, serve, finish } from './lib.mjs';

const PORT = 8096, DK = `  'data_key' => '${randomBytes(32).toString('hex')}',`;
const rec = (id, name, brewery, x = {}) => ({ public_id: id, url: `https://find-sake.me/sake/${id}`, name, brewery: { id: brewery[0], name: brewery[1] }, category: 'junmai', rice: '五百万石（石川県産）', polishing_ratio_pct: 60, abv_pct: 15, sake_meter_value: 3, titratable_acidity: 1.4, ranges: {}, yeast: '協会9号', volumes_ml: [300, 720, 1800], taste: { sweet_dry: 3, acidity: 2, umami: 3, aroma: 4, body: 3, finish: 2, drinkability: 5 }, brewery_confirmed: { spec: true, taste: false }, ...x });
const W1 = [1, '株式会社車多酒造'], W2 = [2, '合名会社中島酒造店'], W3 = [3, '株式会社中村酒造'], W4 = [4, '中野酒造株式会社'];
let data = { dataset: 'ishikawa-sake-data-sakemusubi', version: '2026-11-16', license: 'CC-BY-4.0', records: [
  rec(11, '天狗舞 山廃仕込純米酒', W1),
  rec(12, '五凛 純米大吟醸', W1, { category: 'junmai_daiginjo', polishing_ratio_pct: 49.5, abv_pct: 16.5, ranges: { abv_pct: [16, 17] }, sake_meter_value: -1.5, volumes_ml: [1800] }),
  rec(13, '聖賢 純米大吟醸 天狗舞', W1, { category: 'junmai_daiginjo' }),
  rec(14, 'shu re 特別純米', W1),
  rec(15, '能登末廣 大吟醸', W2, { category: 'daiginjo', sake_meter_value: null, titratable_acidity: null, yeast: null }),
  rec(16, '金澤中村屋 純米吟醸', W3),
  rec(17, '何か 純米', W4),
  rec(18, '天狗舞', W1, { category: 'honjozo' }),
] };
let hits = 0, mode = 'ok';
const ext = createServer((q, s) => { hits++; if (mode === 'down') { s.writeHead(503); return s.end(); } s.writeHead(200, { 'content-type': 'application/json' }); s.end(JSON.stringify(data)); }).listen(PORT);
config(DK + `\n  'musubi_url' => 'http://127.0.0.1:${PORT}/sake_ishikawa.json',`);
sql("INSERT INTO areas VALUES (17, 0, '石川県', '石川縣'), (6, 1, '山形県', '山形縣')");
sql("INSERT INTO breweries (id, seq, area_id, name, zh) VALUES (1, 0, 17, '車多酒造', '車多酒造'), (2, 1, 17, '中島酒造店', '中島酒造店'), (9, 2, 17, '中島酒造店', '中島酒造店'), (3, 3, 17, '中村酒造', '中村酒造'), (5, 4, 6, '中野酒造', '中野酒造')");
sql(`INSERT INTO rankings (ym, area_id, seq, rank_no, score, brand_id) VALUES ('202612', -1, 0, 1, 1, 100)`); sql("INSERT INTO ranking_areas (ym, area_id, seq) VALUES ('202612', 17, 0)");
sql("INSERT INTO brands (id, seq, brewery_id, name, zh) VALUES (100, 0, 1, '天狗舞', '天狗舞'), (101, 1, 1, '五凛', '五凛'), (200, 2, 9, '能登末廣', '能登末廣'), (300, 3, 3, '日榮', '日榮')");

const srv = await serve();
try {
  const a = new Browser(); await a.go('/manage/'); await a.go('/manage/', { do: 'setup', code: setup, u: 'tester', pw: pass, pw2: pass }); await a.go('/manage/', { do: 'login', u: 'tester', pw: pass });
  const key = secretOf(a); await settle(); await a.go('/manage/', { do: 'otp_bind', code: code(key) });

  await a.go('/manage/?p=musubi'); t('匯入頁可開啟', a.status === 200 && a.has('酒結び石川縣開放資料') && a.has('CC BY 4.0') && a.has('已匯入 <b>0</b> 支'), a.html);
  t('開頁不會自動下載', hits === 0);
  await a.go('/manage/?p=data&e=sakes'); t('酒款列表有匯入入口', a.has('?p=musubi'), a.html);

  // 預覽：不寫資料庫
  await a.go('/manage/?p=musubi'); await a.go('/manage/?p=musubi', { do: 'musubi_preview' });
  t('預覽顯示筆數', a.has('對得上銘柄 <b>5</b> 支') && a.has('新的 <b>5</b> 支') && a.has('對不上 <b>3</b> 支'), a.html.match(/<h2>預覽[\s\S]{0,600}/)?.[0]);
  t('預覽列出對不上的與原因', a.has('金澤中村屋 純米吟醸') && a.has('杉玉錄沒有這個銘柄') && a.has('酒造對不上') && a.has('shu re 特別純米'), a.html);
  t('預覽不寫資料庫', sql('SELECT COUNT(*) FROM sakes') === '0');

  // 確認匯入
  await a.go('/manage/?p=musubi', { do: 'musubi_import', expect: '5' });
  t('匯入 5 支', a.has('已匯入 5 支') && sql("SELECT COUNT(*) FROM sakes WHERE source = 'musubi' AND status = 'live'") === '5', a.html.match(/<p class="msg[^<]*/)?.[0]);
  const row = id => sql(`SELECT CONCAT_WS('|', id, brand_id, name, grade, IFNULL(polish,''), abv, IFNULL(ml,''), rice, smv, acidity, yeast, summary, comment_on) FROM sakes WHERE source_id = '${id}'`);
  t('開頭是銘柄名：去掉銘柄、轉繁體、規格齊全', row(11) === '000100-001|100|山廢仕込純米酒|純米|60|15|720|五百萬石（石川縣產）|+3|1.4|協會9號||0', row(11));
  t('範圍酒精度、四捨五入精米、只有一升瓶', row(12) === '000101-001|101|純米大吟釀|純米大吟釀|50|16-17|1800|五百萬石（石川縣產）|-1.5|1.4|協會9號||0', row(12));
  t('品名中間有銘柄名：保留全名', row(13).startsWith('000100-002|100|聖賢 純米大吟釀 天狗舞|純米大吟釀'), row(13));
  t('Sakenowa 重複的酒造取有銘柄的那個；沒有的欄位留白', row(15) === '000200-001|200|大吟釀|大吟釀|60|15|720|五百萬石（石川縣產）|||||0', row(15));
  t('品名只有銘柄時用特定名稱', row(18).split('|')[2] === '本釀造', row(18));
  t('味道 7 軸存成 JSON', JSON.parse(sql("SELECT taste FROM sakes WHERE source_id = '11'")).drinkability === 5);
  t('沒有存蔵元確認', sql("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sakes' AND COLUMN_NAME LIKE '%confirm%'") === '0');
  t('操作紀錄', sql("SELECT COUNT(*) FROM audit_log WHERE action = '匯入酒結び酒款'") === '1');

  // 後台修改後重新匯入：不重複、不蓋掉
  const id11 = sql("SELECT id FROM sakes WHERE source_id = '11'");
  await a.go('/manage/?p=data&e=sakes&id=' + id11); t('酒款頁標出資料來源', a.has('酒結び石川縣開放資料（編號 11') && a.has('name="smv" value="+3"'), a.html);
  await a.go('/manage/?p=data&e=sakes&id=' + id11, { do: 'data_save', id: id11, brand_id: '100', name: '山廃純米（改過）', grade: '純米', polish: '60', smv: '4', acidity: '1.6', summary: '毛哥寫的描述' });
  t('後台可修改；日本酒度自動補正號', sql(`SELECT CONCAT(name, '|', smv, '|', acidity, '|', source) FROM sakes WHERE id = '${id11}'`) === '山廃純米（改過）|+4|1.6|musubi', a.html.match(/<p class="msg[^<]*/)?.[0]);
  await a.go('/manage/?p=data&e=sakes&id=' + id11, { do: 'data_save', id: id11, brand_id: '100', name: 'x', smv: '甘口' }); t('日本酒度格式檢查', a.has('例 +3 或 -1.5'), a.html.match(/<p class="msg[^<]*/)?.[0]);
  data.records.push(rec(19, '五凛 純米酒 新酒', W1));
  await a.go('/manage/?p=musubi'); await a.go('/manage/?p=musubi', { do: 'musubi_preview' });
  t('第二次預覽只算新的', a.has('新的 <b>1</b> 支') && a.has('已匯過 5 支'), a.html.match(/<h2>預覽[\s\S]{0,300}/)?.[0]);
  data.records.push(rec(20, '五凛 生酒', W1));
  await a.go('/manage/?p=musubi', { do: 'musubi_import', expect: '1' }); t('預覽後資料變動就不匯入', a.has('請重新預覽') && sql('SELECT COUNT(*) FROM sakes') === '5', a.html.match(/<p class="msg[^<]*/)?.[0]);
  await a.go('/manage/?p=musubi', { do: 'musubi_preview' }); await a.go('/manage/?p=musubi', { do: 'musubi_import', expect: '2' });
  t('重新匯入只加新的、不蓋掉修改', sql('SELECT COUNT(*) FROM sakes') === '7' && sql(`SELECT name FROM sakes WHERE id = '${id11}'`) === '山廃純米（改過）' && sql("SELECT COUNT(DISTINCT source_id) FROM sakes") === '7');

  // 匯出：新欄位與來源；不匯出 taste、source_id
  await a.go('/manage/?p=backup'); await a.go('/manage/?p=backup', { do: 'dl_site' }); if (!a.html.startsWith('{')) console.log(a.html.match(/<p class="msg[^<]*/)?.[0]); const items = JSON.parse(a.html).files.sakes.items;
  const s12 = items.find(x => x.name === '純米大吟釀');
  t('匯出日本酒度、酸度、酵母與來源', s12 && s12.smv === '-1.5' && s12.acidity === '1.4' && s12.yeast === '協會9號' && s12.source === 'musubi', JSON.stringify(s12));
  t('不匯出味道軸與對方編號', !JSON.stringify(items).includes('drinkability') && !('source_id' in s12));

  // 錯誤處理
  await a.go('/manage/?p=musubi'); mode = 'down'; await a.go('/manage/?p=musubi', { do: 'musubi_preview' }); t('下載失敗有說明', a.has('下載失敗') && a.has('上傳檔案'), a.html.match(/<p class="msg[^<]*/)?.[0]); mode = 'ok';
  data.license = 'CC-BY-NC'; await a.go('/manage/?p=musubi', { do: 'musubi_preview' }); t('授權變了就不匯', a.has('授權不是 CC BY 4.0'), a.html.match(/<p class="msg[^<]*/)?.[0]); data.license = 'CC-BY-4.0';
  data.dataset = 'other'; await a.go('/manage/?p=musubi', { do: 'musubi_preview' }); t('不是這份資料就不匯', a.has('不是酒結び'), a.html.match(/<p class="msg[^<]*/)?.[0]);

  // 未登入
  const g = new Browser(); await g.go('/manage/?p=musubi'); t('未登入不能用', !g.has('酒結び石川縣開放資料') && g.has('登入'));
  srv.noWarnings();
} finally { srv.stop(); ext.close(); }
finish();
