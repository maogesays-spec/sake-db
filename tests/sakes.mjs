// 酒款測試：舊資料表自動更新、編號自動產生（銘柄 6 位＋流水號 3 位）、JAN 檢查碼、銘柄搜尋、匯出格式
import { randomBytes } from 'node:crypto';
import { sql, setup, pass, config, t, Browser, URL0, code, settle, secretOf, serve, finish } from './lib.mjs';

config(`  'data_key' => '${randomBytes(32).toString('hex')}',`);
// 模擬正式資料庫：舊的資料表（編號是整數、沒有 JAN 欄位），並已有一筆舊酒款
sql("DROP TABLE sakes; CREATE TABLE sakes (id INT NOT NULL PRIMARY KEY, seq INT NOT NULL, brand_id INT NOT NULL, name VARCHAR(200) NOT NULL, grade VARCHAR(30) NOT NULL DEFAULT '', score INT NULL, polish INT NULL, price VARCHAR(100) NOT NULL DEFAULT '', tasted_on VARCHAR(10) NOT NULL DEFAULT '', featured TINYINT(1) NOT NULL DEFAULT 0, notes MEDIUMTEXT NOT NULL, image VARCHAR(500) NOT NULL DEFAULT '', video VARCHAR(500) NOT NULL DEFAULT '') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
sql("INSERT INTO areas VALUES (1, 0, 'Tochigi', '栃木縣'), (2, 1, 'Yamagata', '山形縣'); INSERT INTO breweries (id, seq, area_id, name, zh) VALUES (1, 0, 1, '菊の里酒造', '菊之里酒造'), (2, 1, 2, '高木酒造', '高木酒造')");
sql("INSERT INTO brands (id, seq, brewery_id, name, zh) VALUES (3338, 0, 1, '七冠馬', '七冠馬'), (144, 1, 2, '十四代', '十四代'), (130262, 2, 1, '新しい銘柄', '新銘柄'), (5, NULL, 1, '隱藏', '已停用銘柄')");
sql("INSERT INTO sakes (id, seq, brand_id, name, notes) VALUES (7, 0, 144, '舊的酒款', '')");
sql(`INSERT INTO rankings (ym, area_id, seq, rank_no, score, brand_id) VALUES ('202612', -1, 0, 1, 1, 144)`); sql("INSERT INTO ranking_areas (ym, area_id, seq) VALUES ('202612', 1, 0)");

const srv = await serve();
try {
  const a = new Browser(); await a.go('/manage/'); await a.go('/manage/', { do: 'setup', code: setup, u: 'tester', pw: pass, pw2: pass }); await a.go('/manage/', { do: 'login', u: 'tester', pw: pass });
  const key = secretOf(a); await settle(); await a.go('/manage/', { do: 'otp_bind', code: code(key) });

  // 1. 打開酒款頁：資料表自動更新，舊酒款重新編號
  await a.go('/manage/?p=data&e=sakes'); t('酒款頁可開啟', a.status === 200 && a.has('酒款'), a.html);
  t('編號欄位改成文字', /varchar/i.test(sql("SELECT DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sakes' AND COLUMN_NAME = 'id'")));
  t('補上 JAN 欄位', sql("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sakes' AND COLUMN_NAME = 'jan'") === '1');
  t('舊酒款改為新格式', sql('SELECT id FROM sakes') === '000144-001');
  t('列表連到新編號', a.has('id=000144-001'), a.html);

  // 2. 新增：編號自動產生
  // 新增酒款：先選地區 → 銘柄，再填酒款
  await a.go('/manage/?p=data&e=sakes&id=new'); t('新增先選地區', a.has('這支酒在哪個縣') && a.has('area=1') && a.has('栃木縣'), a.html);
  await a.go('/manage/?p=data&e=sakes&id=new&area=1'); t('再選銘柄（只列這個縣、不列停用的）', a.has('brand=3338') && a.has('七冠馬') && !a.has('brand=144') && !a.has('已停用銘柄'), a.html);
  await a.go('/manage/?p=data&e=sakes&id=new&brand=3338'); t('選好銘柄後表單帶入銘柄', a.has('栃木縣 ＞ 菊之里酒造｜七冠馬') && a.has('value="3338"'), a.html);
  await a.go('/manage/?p=data&e=sakes&id=new&brand=3338'); t('表單有銘柄搜尋欄位', a.has('data-brand="one"') && a.has('儲存後自動產生'), a.html);
  t('表單有 JAN 欄位', a.has('name="jan"'), a.html);
  await a.go('/manage/?p=data&e=sakes&id=new', { do: 'data_save', id: '', brand_id: '3338', name: '七冠馬 純米 一番槍', jan: '' });
  t('七冠馬第 1 支是 003338-001', a.has('酒款編號 003338-001') && sql("SELECT name FROM sakes WHERE id = '003338-001'") === '七冠馬 純米 一番槍', a.html.match(/<p class="msg[^\n]{0,300}/)?.[0] + sql('SELECT id, name FROM sakes'));
  await a.go('/manage/?p=data&e=sakes&id=new', { do: 'data_save', id: '', brand_id: '3338', name: '七冠馬 吟醸', jan: '4901234567894' });
  t('第 2 支是 003338-002', sql("SELECT jan FROM sakes WHERE id = '003338-002'") === '4901234567894', a.html);
  await a.go('/manage/?p=data&e=sakes&id=new', { do: 'data_save', id: '', brand_id: '144', name: '十四代 本丸' });
  t('各銘柄各自編號', sql("SELECT COUNT(*) FROM sakes WHERE id = '000144-002'") === '1');
  await a.go('/manage/?p=data&e=sakes&id=new', { do: 'data_save', id: '', brand_id: '130262', name: '六位數銘柄的酒' });
  t('六位數銘柄可用', sql("SELECT COUNT(*) FROM sakes WHERE id = '130262-001'") === '1');
  sql("DELETE FROM sakes WHERE id = '003338-001'");
  await a.go('/manage/?p=data&e=sakes&id=new', { do: 'data_save', id: '', brand_id: '3338', name: '刪掉後再新增' });
  t('刪除後新編號接在目前最大號之後', sql("SELECT COUNT(*) FROM sakes WHERE id = '003338-003'") === '1');

  // 3. 檢查
  const bad = async (n, form, msg) => { await a.go('/manage/?p=data&e=sakes&id=new', { do: 'data_save', id: '', name: '測試', ...form }); t(n, a.has(msg), a.html); };
  await bad('JAN 檢查碼錯誤會擋下', { brand_id: '3338', jan: '4901234567890' }, '檢查碼要正確');
  await bad('JAN 位數不對會擋下', { brand_id: '3338', jan: '12345' }, '檢查碼要正確');
  await bad('停用的銘柄不能用', { brand_id: '5' }, '銘柄編號 5 不存在');
  await bad('沒有選銘柄不能存', { brand_id: '' }, '不能空白');
  await a.go('/manage/?p=data&e=sakes&id=new', { do: 'data_save', id: '', brand_id: '3338', name: 'JAN 有空格', jan: '4901 2345 6789 4' });
  t('JAN 的空格會自動拿掉', sql("SELECT jan FROM sakes WHERE name = 'JAN 有空格'") === '4901234567894', a.html);
  await a.go('/manage/?p=data&e=sakes&id=003338-002'); t('編輯頁可開啟', a.has('七冠馬 吟醸') && a.has('value="003338-002" placeholder'), a.html);
  await a.go('/manage/?p=data&e=sakes&id=003338-002', { do: 'data_save', id: '003338-002', brand_id: '3338', name: '七冠馬 吟醸 改名', jan: '' });
  t('修改不會換編號', sql("SELECT name FROM sakes WHERE id = '003338-002'") === '七冠馬 吟醸 改名', a.html);
  await a.go('/manage/?p=data&e=sakes&id=x%27or1'); t('奇怪的編號回 404', a.status === 404);
  // 酒款層欄位：酒精度、容量、使用米、簡易描述、毛哥評論＋顯示開關
  t('補上酒款層欄位', sql("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sakes' AND COLUMN_NAME IN ('abv','ml','rice','summary','comment','comment_on')") === '6');
  await a.go('/manage/?p=data&e=sakes&id=new&brand=144'); t('表單有新欄位', ['abv', 'ml', 'rice', 'summary', 'comment', 'comment_on'].every(c => a.has(`name="${c}"`)), a.html);
  await bad('酒精度要是數字', { brand_id: '144', abv: '很高' }, '例 15 或 15-16');
  await bad('容量超出範圍', { brand_id: '144', ml: '9' }, '要在 50～20000 之間');
  await bad('開了評論開關但沒寫評論', { brand_id: '144', comment_on: '1', comment: '' }, '毛哥評論是空白的');
  await a.go('/manage/?p=data&e=sakes&id=new', { do: 'data_save', id: '', brand_id: '144', name: '有評論開著', abv: '15～16%', ml: '720', rice: '山田錦', summary: '果香華麗。', comment: '冰的好喝。', comment_on: '1' });
  t('酒精度格式自動整理', sql("SELECT abv FROM sakes WHERE name = '有評論開著'") === '15-16', a.html.match(/<p class="msg[^\n]{0,300}/)?.[0]);
  await a.go('/manage/?p=data&e=sakes&id=new', { do: 'data_save', id: '', brand_id: '144', name: '有評論關著', comment: '還沒審過的評論', summary: '' });
  t('評論可以先存著不開', sql("SELECT comment_on FROM sakes WHERE name = '有評論關著'") === '0', a.html);
  await a.go('/manage/?p=data&e=sakes&id=new', { do: 'data_save', id: '', brand_id: '144', name: '沒喝過的酒款' });
  t('毛哥評分可以空白', sql("SELECT score IS NULL FROM sakes WHERE name = '沒喝過的酒款'") === '1', a.html);
  await a.go('/manage/?p=data&e=sakes&id=003338-002'); await a.go('/manage/?p=data&e=sakes&id=003338-002', { do: 'data_delete', id: '003338-002', sure: '1' }); t('可刪除', sql("SELECT COUNT(*) FROM sakes WHERE id = '003338-002'") === '0', a.html);

  // 4. 其他資料表照常（得獎是流水號、銘柄補充是銘柄編號）
  await a.go('/manage/?p=data&e=brand_extras&id=new'); await a.go('/manage/?p=data&e=brand_extras&id=new', { do: 'data_save', id: '', brand_id: '144', tw_price: 'NT$3,000' }); t('銘柄補充照常新增', sql('SELECT tw_price FROM brand_extras WHERE brand_id = 144') === 'NT$3,000', a.html);
  await a.go('/manage/?p=data&e=brand_extras&id=144'); t('銘柄補充可開啟', a.has('NT$3,000'), a.html);
  await a.go('/manage/?p=data&e=awards&id=new'); await a.go('/manage/?p=data&e=awards&id=new', { do: 'data_save', id: '', year: '2026', competition: 'IWC', award: '金賞', brand: '十四代', source: 'https://example.com/' }); const aw = sql('SELECT id FROM awards LIMIT 1');
  await a.go('/manage/?p=data&e=awards&id=' + aw); t('得獎紀錄照常', a.has('金賞'), a.html);

  // 5. 銘柄搜尋
  const j = async qs => { await a.go('/manage/?p=brands&' + qs); try { return JSON.parse(a.html); } catch { return null; } };
  let r = await j('q=' + encodeURIComponent('七冠')); t('中文搜尋', r?.[0]?.id === 3338 && r[0].brewery === '菊之里酒造' && r[0].area === '栃木縣', a.html);
  r = await j('q=' + encodeURIComponent('高木')); t('可用酒造名搜尋', r?.some(x => x.id === 144), a.html);
  r = await j('q=' + encodeURIComponent('しい')); t('可用日文搜尋', r?.[0]?.id === 130262, a.html);
  r = await j('q=144'); t('可用編號搜尋', r?.[0]?.id === 144, a.html);
  r = await j('q=' + encodeURIComponent('停用')); t('停用的銘柄不會出現', Array.isArray(r) && r.length === 0, a.html);
  r = await j('q=%25'); t('搜尋符號不會全部列出', Array.isArray(r) && r.length === 0, a.html);
  r = await j('ids=' + encodeURIComponent('144,3338,999')); t('用編號查名稱', r?.length === 2, a.html);
  t('搜尋結果是 JSON', /json/.test(a.headers.get('content-type')));
  t('後台允許表單搜尋', /connect-src 'self'/.test((await fetch(URL0 + '/manage/')).headers.get('content-security-policy')));
  const anon = await fetch(URL0 + '/manage/?p=brands&q=' + encodeURIComponent('七冠')); const body = await anon.text(); t('沒登入不能搜尋', !body.includes('菊之里酒造'), body.slice(0, 200));
  await a.go('/manage/?p=guide&id=new'); t('專欄的關聯銘柄有搜尋', a.has('data-brand="many"'), a.html);

  // 6. 匯出給網站的格式
  await a.go('/manage/?p=backup'); await a.go('/manage/?p=backup', { do: 'dl_site' }); const items = JSON.parse(a.html).files.sakes.items;
  t('匯出的編號是新格式', items.length > 0 && items.every(s => /^\d{6}-\d{3}$/.test(s.id) && +s.id.slice(0, 6) === s.brandId), JSON.stringify(items));
  t('匯出包含 JAN', items.some(s => s.jan === '4901234567894'), JSON.stringify(items));
  t('總開關沒開時，評論一律不匯出', !JSON.stringify(items).includes('冰的好喝。'), JSON.stringify(items));
  sql(`CREATE TABLE IF NOT EXISTS settings (k VARCHAR(50) NOT NULL PRIMARY KEY, v MEDIUMTEXT NOT NULL, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4`);
  sql(`INSERT INTO settings (k, v) VALUES ('site', '{"siteUrl":"https://example.com/","showMaogeComment":true}') ON DUPLICATE KEY UPDATE v = VALUES(v)`);
  await a.go('/manage/?p=backup'); await a.go('/manage/?p=backup', { do: 'dl_site' }); const items2 = JSON.parse(a.html).files.sakes.items;
  const on = items2.find(s => s.name === '有評論開著'), off = items2.find(s => s.name === '有評論關著');
  t('匯出酒款層欄位', on && on.abv === '15-16' && on.ml === 720 && on.rice === '山田錦' && on.summary === '果香華麗。', JSON.stringify(on));
  t('打開的評論會匯出', on?.comment === '冰的好喝。', JSON.stringify(on));
  t('關掉的評論不會匯出', off && !('comment' in off) && !JSON.stringify(items2).includes('還沒審過的評論'), JSON.stringify(off));
  t('開關本身不匯出', !items2.some(s => 'comment_on' in s || 'commentOn' in s), JSON.stringify(items));
  srv.noWarnings();
} finally { srv.stop(); }
finish();
