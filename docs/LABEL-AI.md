# 拍酒標辨識（AI，測試中）

使用者拍酒瓶正面的酒標，AI 讀出銘柄、酒造，再對到杉玉錄的銘柄頁。網站「掃條碼查酒」頁與 LINE 都能用。

**預設關閉。** 後台「網站設定」最下方「拍酒標辨識（AI）」打開才會運作，改了立即生效（不用等網站重新產生）。

## 要開放之前

1. 主機 PHP 要 8.1 以上（cPanel →「選擇 PHP 版本」）。後台會顯示目前是否符合。
2. 到 Anthropic Console（https://platform.claude.com/）註冊、儲值、建立 API 金鑰。
3. GitHub → repo 的 Settings → Secrets and variables → Actions → New repository secret，名稱 `ANTHROPIC_API_KEY`，貼上金鑰。**金鑰不要貼在聊天室、email 或文件裡。**
4. 重新部署一次（部署時寫進主機 `inc/ai-secret.php`，網路上讀不到）。
5. 後台打開開關，設定每日張數上限、每人每日上限、模型。

## 後台設定

| 欄位 | 說明 |
|---|---|
| 開放拍酒標辨識 | 關掉後網站的按鈕、LINE 的 📸 按鈕與說明文字都會消失；LINE 傳照片不回覆（和以前一樣） |
| 每日張數上限 | 全站合計（網站＋LINE），到了就暫停到隔天 0 點，避免費用失控 |
| 每人每日上限 | 以 IP（網站）或 LINE 帳號計算 |
| 模型 | Opus 5.6 最準（每張約 NT$0.6）；Sonnet 5.6 約 NT$0.3；Haiku 5.5 約 NT$0.02，但書法字的酒標可能認不出 |

每月最高費用 ≈ 每日上限 × 每張費用 × 30。例如 Opus、每天 50 張：最多約 NT$900／月。實際依照片內容略有不同，以 Anthropic Console 帳單為準；也可以在 Console 設定每月花費上限。

## 收錄範圍與費用控制

- 收錄：日本酒、Craft Sake（クラフトサケ）、梅酒・柚子酒等利口酒、本格燒酎、泡盛。
- 選 Opus 或 Sonnet 時，每張照片先用 Haiku 判斷（約 NT$0.02）；很確定不在範圍內（威士忌、葡萄酒、不是酒標）就不做正式辨識。沒把握時一律交給正式辨識，避免書法字酒標被誤擋。
- 不在範圍內的照片退回使用者的每人張數，但仍算進全站每日張數（避免有人一直拍其他東西）。
- 資料庫（Sakenowa）只有日本酒和少數酒藏梅酒，沒有燒酎。燒酎、泡盛只用酒造比對，列出「同一間酒造的日本酒」；梅酒、Craft Sake 先用銘柄比對，對不到才列同酒造的日本酒。

## 資安與個資

- 照片只在這次請求中傳給 Anthropic，杉玉錄主機不存檔、不寫 log。
- 用量只記「哪一天、誰（IP 或 LINE 帳號的 HMAC 雜湊）用了幾張」，7 天後刪除。
- 網站的接收端（`/form/label.php`）只收本站頁面送出的照片（檢查 Origin），只收 JPEG、PNG、WebP，4 MB 以內。
- 資料庫連不上、金鑰沒設定、PHP 版本不夠時一律視為關閉。
- 程式：`hosting/inc/label.php`（設定、上限、比對）、`hosting/inc/label-ai.php`（Anthropic 官方 PHP SDK，版本鎖在 `hosting/inc/composer.lock`）、`hosting/form/label.php`、`api-src/line.php`。測試：`tests/label.mjs`（假的 Anthropic 伺服器，不花錢）。
