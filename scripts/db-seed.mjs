// 一次性寫入：部署上傳完成後呼叫 manage/seed.php（SAKEGO_DB_URL 是 /manage/ 網址）（hosting/inc/seeds.php 裡還沒套用過的項目才會寫入）
import { call } from './db-api.mjs';
const r = await (await call('seed.php', '{}')).json().catch(() => ({}));
if (r.result !== 'ok') throw new Error('一次性寫入沒有完成');
console.log(JSON.stringify(r.seeds, null, 1));
