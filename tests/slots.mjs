// 哪裡買排序測試：預設不改變順序、贊助優先、每支酒各自設定、API 格式不變、備份可還原
import { spawnSync } from 'node:child_process';
import { randomBytes } from 'node:crypto';
import { join } from 'node:path';
import { ROOT, sql, setup, pass, config, t, Browser, code, settle, secretOf, serve, finish } from './lib.mjs';

config(`  'data_key' => '${randomBytes(32).toString('hex')}',`);
const run = () => { const r = spawnSync('php', ['-d', 'error_reporting=E_ALL', '-d', 'display_errors=stderr', join(ROOT, 'tests', 'slots-unit.php')], { encoding: 'utf8', maxBuffer: 1 << 26 }); if (r.status !== 0 || r.stderr) { t('查詢程式沒有錯誤', false, r.stderr + r.stdout); return {}; } return JSON.parse(r.stdout); };
const same = (n, a, b) => t(n, JSON.stringify(a) === JSON.stringify(b), JSON.stringify(a) + ' 應為 ' + JSON.stringify(b));
// 模擬正式資料庫：還沒有這兩個欄位
sql('ALTER TABLE shop_brands DROP COLUMN sort_order, DROP COLUMN sponsored');
sql("INSERT INTO areas VALUES (1, 0, 'a', 'a'); INSERT INTO breweries (id, seq, area_id, name, zh) VALUES (1, 0, 1, 'b', '測試酒造'); INSERT INTO brands (id, seq, brewery_id, name, zh) VALUES (101, 0, 1, 'c', '測試銘柄'), (102, 1, 1, 'd', '第二銘柄'), (103, 2, 1, 'e', '沒有店的銘柄')");
sql(`INSERT INTO rankings (ym, area_id, seq, rank_no, score, brand_id) VALUES ('202612', -1, 0, 1, 1, 101)`); sql("INSERT INTO ranking_areas (ym, area_id, seq) VALUES ('202612', 1, 0)");
const S = [['甲店', '臺北市', '25.0331, 121.5651', '免費', 1], ['乙店', '臺北市', '25.0400, 121.5650', '免費', 1], ['丙店', '新北市', '25.0500, 121.5650', '免費', 1], ['丁店', '高雄市', '22.6200, 120.3000', '免費', 1], ['戊店', '高雄市', '22.6300, 120.3000', '推薦', 1], ['隱藏店', '臺北市', '25.0332, 121.5650', '免費', 0]];
S.forEach(([n, c, g, tier, on], i) => sql(`INSERT INTO shops (seq, review_status, enabled, name, type, city, address, address_key, geo_text, tier, reviewed_by) VALUES (${i}, '${on ? 'approved' : 'pending'}', ${on}, '${n}', '酒舖', '${c}', '${n}路1號', '${n}路1號', '${g}', '${tier}', 'x'); INSERT INTO shop_brands (shop_id, brand_id, pos) VALUES (${i + 1}, 101, 0), (${i + 1}, 102, 1)`));

const srv = await serve();
try {
  const old = run(), DEF = ['戊店*', '乙店', '甲店', '丙店', '丁店'], NEAR = ['甲店', '乙店', '丙店', '戊店*', '丁店'];
  same('還沒有欄位時照原順序', old.b101, DEF); same('附近店家照距離', old.near101, NEAR);
  const a = new Browser(); await a.go('/manage/'); await a.go('/manage/', { do: 'setup', code: setup, u: 'tester', pw: pass, pw2: pass }); await a.go('/manage/', { do: 'login', u: 'tester', pw: pass });
  const key = secretOf(a); await settle(); await a.go('/manage/', { do: 'otp_bind', code: code(key) });
  await a.go('/manage/?p=backup'); await a.go('/manage/?p=backup', { do: 'dl_site' }); const site0 = JSON.parse(a.html); t('沒設定時匯出沒有多欄位', !a.has('slots'));
  // 打開頁面就補上欄位，順序不變
  await a.go('/manage/?p=slots'); t('列出有店家的銘柄', a.has('測試銘柄') && a.has('第二銘柄') && !a.has('沒有店的銘柄') && a.has('6 家'), a.html); t('欄位已補上', sql("SELECT COUNT(*) FROM shop_brands WHERE sort_order IS NULL AND sponsored = 0") === '12');
  const mid = run(); for (const k of ['b101', 'b102', 'near', 'near101', 'keys', 'nearKeys', 'v']) same('補欄位後不變：' + k, mid[k], old[k]);
  await a.go('/manage/?p=backup'); await a.go('/manage/?p=backup', { do: 'dl_site' }); same('補欄位後匯出不變', JSON.parse(a.html).files, site0.files);
  await a.go('/manage/?p=slots&q=' + encodeURIComponent('第二')); t('可搜尋', a.has('第二銘柄') && !a.has('測試銘柄'), a.html); await a.go('/manage/?p=slots&q=%25'); t('搜尋符號不會全部列出', a.has('沒有符合'), a.html);
  const page = '/manage/?p=slots&b=101', names = () => [...a.html.matchAll(/<td class="n1">(.*?)<td><a href="\?shop=\d+">(.*?)<\/a>/g)].map(m => m[1] + m[2]);
  await a.go(page); t('不公開的店有標示', a.has('—<td><a href="?shop=6">隱藏店') && a.has('目前不公開'), a.html);
  same('公開店家的位置', names().filter(x => x[0] !== '—'), ['1戊店', '2乙店', '3甲店', '4丙店', '5丁店']);
  // 儲存
  const save = (o = {}, sp = []) => a.go(page, { do: 'slots_save', ...Object.fromEntries([1, 2, 3, 4, 5, 6].map(i => [`order[${i}]`, String(o[i] ?? '')])), ...Object.fromEntries(sp.map(i => [`sp[${i}]`, 'on'])) });
  await save(); t('沒改就說沒有變動', a.has('沒有變動'), a.html); t('沒改不留紀錄', sql("SELECT COUNT(*) FROM audit_log WHERE action = '調整哪裡買順序'") === '0');
  for (const v of ['0', '-1', '1.5', 'abc', '10000']) { await save({ 1: v, 2: 1 }, [2]); t(`順序「${v}」不收，整筆不存`, a.has('沒有儲存') && sql('SELECT COUNT(*) FROM shop_brands WHERE sponsored = 1 OR sort_order IS NOT NULL') === '0', a.html); }
  await save({ 3: 1, 2: 2 }); const o1 = run(); same('只填順序：付費店仍在前，再照順序', o1.b101, ['戊店*', '丙店', '乙店', '甲店', '丁店']); same('只填順序不影響附近的距離排序', o1.near101, NEAR); same('另一支酒不受影響', o1.b102, DEF);
  await save({ 3: 5, 4: '２', 1: 1, 6: 1 }, [3, 4, 6]); t('儲存成功，全形數字也可以', a.has('已儲存') && sql('SELECT sort_order FROM shop_brands WHERE shop_id = 4 AND brand_id = 101') === '2', a.html);
  const x = run(), W = ['丁店*', '丙店*', '戊店*', '甲店', '乙店'];
  same('贊助在前並照順序', x.b101, W); same('API 銘柄查詢一致', x.api101, W); same('最後正常清單也一致', x.last101, W); same('沒有版位的舊清單照原順序', x.old101, DEF);
  same('另一支酒不受影響', x.b102, DEF); same('指定銘柄：附近的贊助店優先，遠的不插隊', x.near101, ['丙店*', '甲店', '乙店', '戊店*', '丁店*']); same('最後正常清單的附近店家一致', x.lastNear101, x.near101); same('舊清單的附近店家照距離', x.oldNear101, NEAR); same('沒指定銘柄不受影響', x.near, NEAR); same('另一支酒的附近不受影響', x.near102, NEAR);
  same('API 欄位不變', [x.keys, x.nearKeys], [old.keys, old.nearKeys]); t('查詢快取會換新', x.v !== old.v);
  t('不公開的店不會因為贊助而出現', !JSON.stringify([x.b101, x.near101]).includes('隱藏店')); same('後台位置跟著變', names().filter(n => n[0] !== '—').slice(0, 2), ['1丁店', '2丙店']);
  t('留下操作紀錄', sql("SELECT COUNT(*) FROM audit_log WHERE action = '調整哪裡買順序' AND target = 'brand:101'") === '2'); await a.go('/manage/?p=log'); t('紀錄看得懂', a.has('丁店（2・贊助）'), a.html);
  // 匯出給網站
  await a.go('/manage/?p=backup'); await a.go('/manage/?p=backup', { do: 'dl_site' }); const shops = JSON.parse(a.html).files.shops.shops; same('匯出版位', shops.map(s => [s.name, s.slots ?? null]), [['甲店', [{ brandId: 101, order: 1, sponsored: false }]], ['乙店', null], ['丙店', [{ brandId: 101, order: 5, sponsored: true }]], ['丁店', [{ brandId: 101, order: 2, sponsored: true }]], ['戊店', null]]);
  // 其他操作不會弄丟設定
  await a.go('/manage/?shop=4'); t('店家頁可以點到排序', a.has('?p=slots&amp;b=101'), a.html); await a.go('/manage/?shop=4', { do: 'save', id: '4', name: '丁店', type: '酒舖', city: '高雄市', address: '丁店路1號', phone: '', url: '', note: 'x', geo: '22.6200, 120.3000', brands: '102,101', verified: '' }); same('改店家資料後版位還在', run().b101, W);
  await a.go('/manage/?shop=4', { do: 'save', id: '4', name: '丁店', type: '酒舖', city: '高雄市', address: '丁店路1號', phone: '', url: '', note: 'x', geo: '22.6200, 120.3000', brands: '102', verified: '' }); same('拿掉銘柄就不再出現', run().b101, ['丙店*', '戊店*', '甲店', '乙店']);
  same('還原演練通過', x.drill, []); sql('DELETE FROM shop_brands'); const r = spawnSync('mysql', ['-uroot', '-proot', 'sakego_ci'], { input: x.backup, encoding: 'utf8' }); t('備份可匯入', r.status === 0, r.stderr); same('還原後版位相同', run().b101, W);
  // 清空＝回到原本
  await a.go(page); await save(); same('全部清空就回到原本的順序', run().b101, DEF);
  await a.go('/manage/?p=slots&b=103'); t('沒有店家的銘柄有說明', a.has('還沒有店家販售這支酒'), a.html); await a.go('/manage/?p=slots&b=999'); t('不存在的銘柄', a.has('找不到這支銘柄'), a.html);
  const g = new Browser(); await g.go('/manage/?p=slots'); t('沒登入看不到', !g.has('測試銘柄'), g.html); await a.go(page); const c = a.csrf; a.csrf = () => 'bad'; await save({ 1: 1 }, [1]); a.csrf = c; t('沒有頁面憑證不能存', a.status === 403 && sql('SELECT COUNT(*) FROM shop_brands WHERE sponsored = 1') === '0', a.html);
  srv.noWarnings();
} finally { srv.stop(); }
finish();
