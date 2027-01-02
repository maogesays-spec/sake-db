// 銘柄／酒造編號與外部對照規則（2027-01-02）：自己的編號是主鍵、Sakenowa 編號可空、不硬湊、疑似同筆人工確認、回填不覆蓋
import { randomBytes } from 'node:crypto';
import { sql, config, t, Browser, URL0, setup, pass, sync, code, settle, secretOf, serve, finish } from './lib.mjs';

config(`  'data_key' => '${randomBytes(32).toString('hex')}',\n  'sync_key' => '${sync}',`);
// 假的 Sakenowa 資料：47 個縣、每縣一間酒造、60 個銘柄
const KEN = ['北海道', '青森県', '岩手県', '宮城県', '秋田県', '山形県', '福島県', '茨城県', '栃木県', '群馬県', '埼玉県', '千葉県', '東京都', '神奈川県', '新潟県', '富山県', '石川県', '福井県', '山梨県', '長野県', '岐阜県', '静岡県', '愛知県', '三重県', '滋賀県', '京都府', '大阪府', '兵庫県', '奈良県', '和歌山県', '鳥取県', '島根県', '岡山県', '広島県', '山口県', '徳島県', '香川県', '愛媛県', '高知県', '福岡県', '佐賀県', '長崎県', '熊本県', '大分県', '宮崎県', '鹿児島県', '沖縄県'];
function sakenowa(extra = []) {
  const areas = KEN.map((n, i) => ({ id: i + 1, name: n, zh: n.replace(/県$/, '縣') }));
  const breweries = KEN.map((n, i) => ({ id: i + 1, name: '酒造' + (i + 1), zh: '酒造' + (i + 1), areaId: i + 1 }));
  const brands = Array.from({ length: 60 }, (_, i) => ({ id: i + 1, name: '銘柄' + (i + 1), zh: '銘柄' + (i + 1), breweryId: (i % 47) + 1 })).concat(extra);
  // 正式資料的排名、風味圖有少數編號不在銘柄清單（123456 就是這種）
  const charts = brands.map(b => ({ brandId: b.id, f1: 0.5, f2: 0.4, f3: 0.3, f4: 0.2, f5: 0.1, f6: 0.6 })).concat([{ brandId: 123456, f1: 0.1, f2: 0.1, f3: 0.1, f4: 0.1, f5: 0.1, f6: 0.1 }]);
  const overall = brands.map((b, i) => ({ rank: i + 1, score: 90 - i * 0.1, brandId: b.id })).concat([{ rank: brands.length + 1, score: 1, brandId: 123456 }]);
  return { areas: { areas }, breweries: { breweries }, brands: { brands }, 'flavor-tags': { tags: [{ id: 1, tag: '華やか', zh: '華麗' }] }, 'flavor-charts': { flavorCharts: charts }, 'brand-flavor-tags': { flavorTags: brands.map(b => ({ brandId: b.id, tagIds: [1] })) },
    rankings: { yearMonth: '202612', overall, areas: areas.map(a => ({ areaId: a.id, ranking: brands.filter(b => ((b.breweryId - 1) % 47) + 1 === a.id).map((b, i) => ({ rank: i + 1, score: 80, brandId: b.id })) })) } };
}
const push = async x => { const r = await fetch(URL0 + '/manage/import.php', { method: 'POST', headers: { 'X-Sync-Key': sync, 'Content-Type': 'application/json' }, body: JSON.stringify(x) }); return [r.status, await r.text()]; };
const csv = rows => rows.map(r => r.join(',')).join('\n') + '\n';
async function upload(a, text) { // 兩段式：上傳預覽 → 確認寫入
  const fd = new FormData(); fd.append('csrf', a.csrf()); fd.append('csv', new Blob([text], { type: 'text/csv' }), 'ids.csv');
  const r = await fetch(URL0 + '/manage/?p=sakeimport', { method: 'POST', body: fd, headers: { cookie: [...a.jar].map(x => x.join('=')).join('; ') } }); a.html = await r.text();
  const id = r.url.match(/preview=(\d+)/)?.[1]; if (id) await a.go('/manage/?p=sakeimport', { do: 'imp_confirm', id }); return a;
}
const pend = w => sql(`SELECT id FROM import_pending WHERE status = 'pending' AND ${w} ORDER BY id`).split('\n').filter(Boolean);
async function act(a, ids, act, target = '', note = '') { const f = new URLSearchParams({ csrf: a.csrf(), act, target, note }); ids.forEach(i => f.append('ids[]', i)); const r = await fetch(URL0 + '/manage/?p=pending', { method: 'POST', body: f, headers: { cookie: [...a.jar].map(x => x.join('=')).join('; ') } }); a.html = await r.text(); return a; }
const site = async a => { await a.go('/manage/?p=backup'); await a.go('/manage/?p=backup', { do: 'dl_site' }); return JSON.parse(a.html).files; };

sql("INSERT INTO ranking_areas (ym, area_id, seq) VALUES ('202611', 1, 0)"); // 匯出需要至少一個月的排名（正式資料庫一定有）
const srv = await serve();
try {
  let [st, body] = await push(sakenowa()); t('第一次同步', st === 200 && body.includes('updated'), body);
  const a = new Browser(); await a.go('/manage/'); await a.go('/manage/', { do: 'setup', code: setup, u: 'tester', pw: pass, pw2: pass }); await a.go('/manage/', { do: 'login', u: 'tester', pw: pass });
  const key = secretOf(a); await settle(); await a.go('/manage/', { do: 'otp_bind', code: code(key) });
  t('不在銘柄清單的排名照原編號存', sql('SELECT COUNT(*) FROM rankings WHERE brand_id = 123456') === '1' && sql('SELECT COUNT(*) FROM flavor_charts WHERE brand_id = 123456') === '1');
  t('既有資料的 Sakenowa 編號＝原編號', sql('SELECT COUNT(*) FROM brands WHERE sakenowa_id = id') === '60' && sql("SELECT COUNT(*) FROM breweries WHERE sakenowa_id = id AND source = 'sakenowa'") === '47');

  // 驗收 1：手動建一筆無 Sakenowa 對應的銘柄
  await a.go('/manage/?p=ids&view=new');
  await a.go('/manage/?p=ids&view=new', { view: 'new', do: 'id_create', name: '銘柄1', zh: '', brewery: '1', src: 'admin' });
  t('已經有的銘柄不能重建', a.has('已經有這個銘柄') && sql("SELECT COUNT(*) FROM brands WHERE id >= 900001") === '0', a.html);
  await a.go('/manage/?p=ids&view=new', { view: 'new', do: 'id_create', name: 'テスト銘柄', zh: '測試銘柄', wname: 'テスト酒造', wzh: '測試酒造', area: '35', src: 'admin' });
  t('新增銘柄：自己的編號', sql('SELECT CONCAT_WS(\'|\', id, IFNULL(sakenowa_id, \'NULL\'), source, brewery_id) FROM brands WHERE zh = \'測試銘柄\'') === '900001|NULL|admin|900001', sql('SELECT * FROM brands WHERE id >= 900001'));
  t('新酒造也是自己的編號、Sakenowa 編號空白', sql("SELECT CONCAT_WS('|', id, IFNULL(sakenowa_id, 'NULL'), source, area_id) FROM breweries WHERE id = 900001") === '900001|NULL|admin|35');
  sql("INSERT INTO brand_extras (brand_id, seq, description) VALUES (900001, 0, '杉玉錄自己寫的介紹')");
  let S = await site(a); let own = S.brands.brands.find(b => b.id === 900001);
  t('網站資料標記沒有 Sakenowa 評分', own && own.own === true && !S.brands.brands.find(b => b.id === 1).own, JSON.stringify(own));
  // 驗收 3：排名只收錄有分數的
  t('排名不出現自建銘柄', !JSON.stringify(S.rankings).includes('900001') && !S['flavor-charts'].flavorCharts.some(c => c.brandId === 900001));
  await a.go('/manage/?p=ids&view=own'); t('未對應清單列出', a.has('測試銘柄') && a.has('後台手建') && a.has('測試酒造'));

  // 驗收 2：匯入：完全比對／比對不到／疑似同筆
  const H = ['資料來源', '地區_縣', '酒造', '酒造_日文', '銘柄', '銘柄_日文', '酒款名'];
  await upload(a, csv([H,
    ['酒造官網', '青森縣', '酒造2', '酒造2', '銘柄2', '銘柄2', '完全比對的酒'],
    ['酒造官網', '山口縣', '新酒造', '新酒造株式会社', '新銘柄', '新しい銘柄', '新銘柄 純米'],
    ['酒造官網', '山口縣', '新酒造', '新酒造株式会社', '新銘柄', '新しい銘柄', '新銘柄 吟醸'],
    ['酒造官網', '岩手縣', '酒造3', '酒造3', '銘柄３', '銘柄　３', '很像的酒 A'],
    ['酒造官網', '岩手縣', '酒造3', '酒造3', '銘柄３', '銘柄　３', '很像的酒 B'],
    ['酒造官網', '宮城縣', '別的酒造', '別の酒造', '銘柄4', '銘柄4', '同名不同酒造'],
  ]));
  t('匯入結果', a.has('實際寫入 <b>1</b>') && a.has('進待處理（含疑似重複）<b>5</b>'), (a.html.match(/<p class="tr-sum">.*?<\/p>/) || [a.html.slice(0, 600)])[0]);
  t('完全比對：直接寫入', sql("SELECT brand_id FROM sakes WHERE name = '完全比對的酒'") === '2');
  t('比對不到：不自動建銘柄、酒造', sql("SELECT COUNT(*) FROM brands WHERE zh = '新銘柄'") === '0' && sql("SELECT COUNT(*) FROM import_pending WHERE reason = 'nobrew'") === '2');
  t('疑似同筆沒有自動合併', sql("SELECT COUNT(*) FROM sakes WHERE name LIKE '很像的酒%' OR name = '同名不同酒造'") === '0' && sql("SELECT COUNT(*) FROM import_pending WHERE reason = 'name'") === '3');
  await a.go('/manage/?p=pending'); t('待處理列出候選', a.has('未處理（5）') && a.has('很像的酒 A') && a.has('銘柄3') && a.has('同名不同酒造') && a.has('銘柄4') && a.has('缺對應酒造'), a.html);
  const p3 = pend("raw_json LIKE '%很像的酒%'"), p4 = pend("raw_json LIKE '%同名不同酒造%'"), pn = pend("reason = 'nobrew'");
  await act(a, p3, 'attach', 'b99'); t('不存在的編號不接受', a.has('沒有處理 2 筆') && pend("reason = 'name'").length === 3, a.html.match(/class="msg[^"]*">[^<]*/)?.[0]);
  await act(a, p3, 'attach', 'b3');
  t('改掛既有（批次 2 筆）：酒款寫入、記住寫法', sql("SELECT COUNT(*) FROM sakes WHERE brand_id = 3 AND name LIKE '很像的酒%'") === '2' && sql("SELECT COUNT(*) FROM id_alias WHERE brand_id = 3") === '1' && pend('1').length === 3, a.html.match(/class="msg[^"]*">[^<]*/)?.[0]);
  await act(a, pn, 'create');
  t('確認新增：建新酒造＋銘柄（自己的編號、Sakenowa 留空、來源小豆掃描）', sql("SELECT CONCAT_WS('|', b.id, IFNULL(b.sakenowa_id, 'NULL'), b.source, b.name, b.zh, w.id, w.name, w.area_id, IFNULL(w.sakenowa_id, 'NULL')) FROM brands b JOIN breweries w ON w.id = b.brewery_id WHERE b.zh = '新銘柄'") === '900002|NULL|scan|新しい銘柄|新銘柄|900002|新酒造株式会社|35|NULL', sql("SELECT * FROM brands WHERE id > 900000"));
  t('同一批的第二支接到剛建的銘柄', sql("SELECT COUNT(*) FROM sakes WHERE brand_id = 900002") === '2' && sql("SELECT COUNT(*) FROM brands WHERE zh = '新銘柄'") === '1' && sql("SELECT COUNT(*) FROM breweries WHERE name = '新酒造株式会社'") === '1');
  await act(a, p4, 'create');
  t('確認不是同一個：建新銘柄', sql("SELECT CONCAT_WS('|', b.id, IFNULL(b.sakenowa_id, 'NULL'), w.area_id) FROM sakes s JOIN brands b ON b.id = s.brand_id JOIN breweries w ON w.id = b.brewery_id WHERE s.name = '同名不同酒造'") === '900003|NULL|4', sql("SELECT * FROM brands WHERE id > 900000"));
  await upload(a, csv([H, ['酒造官網', '岩手縣', '酒造3', '酒造3', '銘柄３', '銘柄　３', '很像的酒 C']]));
  t('確認過的寫法下次直接對上', a.has('進待處理（含疑似重複）<b>0</b>') && sql("SELECT brand_id FROM sakes WHERE name = '很像的酒 C'") === '3');
  t('紀錄：新建、確認', sql("SELECT COUNT(*) FROM id_links WHERE action = 'create'") === '6' && sql("SELECT COUNT(*) FROM id_links WHERE action = 'confirm'") >= '1', sql("SELECT GROUP_CONCAT(CONCAT(kind, own_id, action)) FROM id_links"));
  await a.go('/manage/?p=pending&view=done'); t('處理紀錄', a.has('改掛既有') && a.has('確認新增') && a.has('tester'), a.html);

  // 同步不影響自建的；Sakenowa 之後收錄了同一個銘柄 → 同步另建一筆
  const later = [{ id: 61, name: 'テスト銘柄', zh: 'テスト銘柄SN', breweryId: 35 }];
  [st, body] = await push(sakenowa(later)); t('第二次同步', st === 200, body);
  t('自建的沒有被同步隱藏或改名', sql("SELECT CONCAT_WS('|', zh, seq IS NOT NULL, IFNULL(sakenowa_id, 'NULL')) FROM brands WHERE id = 900001") === '測試銘柄|1|NULL' && sql('SELECT seq IS NOT NULL FROM breweries WHERE id = 900002') === '1');
  t('Sakenowa 新收錄的沿用 Sakenowa 編號', sql("SELECT CONCAT_WS('|', id, sakenowa_id, source) FROM brands WHERE sakenowa_id = 61") === '61|61|sakenowa');

  // 驗收 4：回填
  await a.go('/manage/?p=ids&view=own'); t('回填候選', a.has('Sakenowa 61') && a.has('テスト銘柄SN'), a.html);
  await a.go('/manage/?p=ids&view=own', { view: 'own', do: 'id_fill', kind: 'brand', id: '900001', sn_pick: '61' });
  t('沒勾人工確認不回填', a.has('請勾選') && sql('SELECT sakenowa_id IS NULL FROM brands WHERE id = 900001') === '1');
  await a.go('/manage/?p=ids&view=own', { view: 'own', do: 'id_fill', kind: 'brand', id: '900002', sn: '2', sure: '1' });
  t('已經對應到別的銘柄的編號不接受', a.has('已經有一筆在使用中（編號 2') && sql('SELECT sakenowa_id IS NULL FROM brands WHERE id = 900002') === '1', (a.html.match(/class="msg[^"]*">[^<]*/) || [''])[0] + sql('SELECT CONCAT_WS(\'|\', id, source, sakenowa_id) FROM brands WHERE sakenowa_id = 2'));
  await a.go('/manage/?p=ids&view=own', { view: 'own', do: 'id_fill', kind: 'brand', id: '900001', sn_pick: '61', sure: '1' });
  t('回填 sakenowa_id', sql('SELECT sakenowa_id FROM brands WHERE id = 900001') === '61');
  t('同步建的那筆併入、隱藏', sql("SELECT CONCAT_WS('|', IFNULL(sakenowa_id, 'NULL'), source, merged_into, IFNULL(seq, 'NULL')) FROM brands WHERE id = 61") === 'NULL|merged|900001|NULL');
  t('評分、排名、風味接到自己的編號', sql('SELECT COUNT(*) FROM flavor_charts WHERE brand_id = 900001') === '1' && sql('SELECT COUNT(*) FROM rankings WHERE brand_id = 900001') > '0' && sql('SELECT COUNT(*) FROM rankings WHERE brand_id = 61') === '0');
  t('回填紀錄', sql("SELECT CONCAT_WS('|', kind, own_id, sakenowa_id, username) FROM id_links WHERE action = 'fill'") === 'brand|900001|61|tester', sql("SELECT GROUP_CONCAT(CONCAT_WS('|', kind, own_id, sakenowa_id, username)) FROM id_links WHERE action = 'fill'"));
  S = await site(a); own = S.brands.brands.find(b => b.id === 900001);
  t('回填後顯示評分區塊', own && !own.own && S['flavor-charts'].flavorCharts.some(c => c.brandId === 900001) && S.rankings.overall.some(r => r.brandId === 900001) && !S.brands.brands.some(b => b.id === 61));
  t('自建介紹、名稱沒被覆蓋', own.zh === '測試銘柄' && S['brands-extra'].items.find(x => x.brandId === 900001)?.description === '杉玉錄自己寫的介紹');
  [st, body] = await push(sakenowa(later)); t('回填後再同步', st === 200, body);
  t('再同步：接到同一筆、名稱照杉玉錄、不會再多一筆', sql("SELECT CONCAT_WS('|', zh, seq IS NOT NULL) FROM brands WHERE id = 900001") === '測試銘柄|1' && sql('SELECT COUNT(*) FROM brands WHERE sakenowa_id = 61') === '1' && sql('SELECT COUNT(*) FROM rankings WHERE brand_id = 900001') > '0' && sql('SELECT seq IS NULL FROM brands WHERE id = 61') === '1');
  await a.go('/manage/?p=ids&view=log'); t('對照紀錄頁', a.has('回填 Sakenowa 編號') && a.has('疑似同筆確認'));
  t('沒有 PHP 警告', !/PHP (Warning|Notice|Fatal)|Uncaught/.test(srv.log()), srv.log().split('\n').filter(l => /PHP/.test(l)).slice(0, 5).join('\n'));
} finally { srv.stop(); }
finish();
