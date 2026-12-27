# 資安說明與檢查紀錄

## 架構與攻擊面

杉玉錄是放在 GitHub Pages 的靜態網站，沒有自己的伺服器、資料庫或會員系統，主要風險集中在：

| 風險 | 說明 | 防護 |
|---|---|---|
| 跨站腳本（XSS） | 酒名、得獎、廣告等外部資料被插入網頁 | 所有文字一律跳脫；數字欄位強制轉數字；網址只接受 `https://` 或站內 `data/` 路徑；CSP 只允許本站腳本 |
| 後台權杖外洩 | 後台用 GitHub 權杖登入，權杖存在瀏覽器 | 權杖只授權本 repo 的 Contents；建議 90 天到期；網站有 CSP 降低 XSS 竊取風險 |
| 惡意連結 | 廣告、來源連結 | 擋掉 `javascript:`、`data:` 等；外部連結加 `rel="noopener"`，廣告加 `rel="sponsored"` |
| 供應鏈 | 第三方程式被竄改 | GitHub Actions 鎖定 commit SHA；npm 套件鎖定版本並用 `npm ci`；後台程式放在本站，不從 CDN 載入 |
| 點擊劫持 | 後台被嵌入其他網站 | 後台偵測到被嵌入 iframe 時自動跳出 |
| 密碼外洩 | 金鑰被 commit 進 repo | 每次推送掃描目前檔案與 git 歷史 |

## 網站設定

- **Content-Security-Policy**（`index.html`）：`script-src 'self'`，不允許內嵌或外部腳本；圖片只允許本站與 https；`object-src 'none'`；`base-uri 'self'`；`upgrade-insecure-requests`
- **Referrer-Policy**：`strict-origin-when-cross-origin`
- **HTTPS**：github.io 已列入瀏覽器 HSTS 預載清單，強制 HTTPS
- 後台頁面加上 `noindex`，不會被搜尋引擎收錄

## GitHub Pages 的限制

GitHub Pages 不能自訂 HTTP 標頭，所以以下項目無法設定：`X-Frame-Options`、`frame-ancestors`、`Permissions-Policy`、HTTP 標頭版的 CSP。前台沒有登入或付款功能，被嵌入 iframe 的風險低；後台另以程式防止被嵌入。若日後需要這些標頭，可改用 Cloudflare Pages 或 Netlify。

## 帳號安全（請 repo 擁有者確認）

- [ ] GitHub 帳號開啟兩步驟驗證（2FA）
- [ ] Settings → Pages 勾選 **Enforce HTTPS**
- [ ] 後台權杖使用 Fine-grained token、只授權本 repo、Contents 讀寫、設定到期日
- [ ] Claude GitHub App 只授權本 repo（目前設定即是）

## 檢查紀錄

### 2026-11-30

| 項目 | 工具 | 結果 |
|---|---|---|
| 密碼與金鑰（目前檔案） | detect-secrets 1.5.0 | 0 筆 |
| 密碼與金鑰（git 歷史） | 規則比對 | 0 筆 |
| 套件漏洞 | npm audit | 0 筆 |
| XSS 人工檢查 | 逐一檢查 `app.js` 所有資料插入點 | 發現 2 類問題，已修正（見下） |
| XSS 實際攻擊測試 | Playwright：在 10 類資料欄位塞入攻擊字串，逐頁瀏覽並觸發事件 | 修正前：3 處被注入；修正後：0 處 |
| 程式碼弱點規則掃描 | semgrep 1.187.0（p/javascript、p/xss、p/secrets、p/github-actions），於 GitHub Actions 執行 | 116 條規則、14 個檔案：0 筆 |

**已修正的問題**

1. **排名月份（`yearMonth`）未跳脫**：直接插入首頁與地區頁。修正：只接受 6 位數字。
2. **數字欄位未驗證**：編號、名次、分數等被當成數字直接插入 HTML，若資料來源被竄改可注入屬性。修正：資料讀入時一律轉成數字，無效資料剔除。
3. 另外加強：廣告與銘柄補充資料讀入時只保留已知欄位並轉成字串；圖片網址改為只接受 `https://` 或站內 `data/` 路徑（擋掉 `http:`、`javascript:`、`..`）。

### 2026-12-18：SEO 改造（真實網址、預先產生 HTML、社群與 LINE）

| 項目 | 方法 | 結果 |
|---|---|---|
| 程式碼弱點 | semgrep 1.187.0（116 條規則、17 個檔案），GitHub Actions | 0 筆 |
| 密碼與金鑰 | detect-secrets ＋ git 歷史比對 | 0 筆 |
| 套件漏洞（含新增的 jsdom 31.0.1，僅建置時使用，不會上線） | npm audit | 0 筆 |
| 建置產物注入 | 以惡意資料建置 1,651 頁，HTML 解析器逐頁檢查事件屬性、inline script、危險連結 | 0 處 |
| JSON-LD 跳出 | 酒名含 `</script><script>…` | 已轉義為 `\u003c`，無法跳出 |
| 網站設定驗證 | 社群網址填 `javascript:`、LINE 連結填非官方網域、ID 與正式網址含 HTML | 全部被丟棄 |
| 瀏覽器實測 | Playwright：9 個頁面＋4 次站內換頁、搜尋網址與搜尋框注入、竄改的舊網址 | 無執行、無對話框、無危險 DOM |

**設計上的防護**
- 建置程式以 `node:vm` 執行本 repo 的 `app.js`，不使用 `eval`；資料只從建置資料夾讀取，不連外網。
- 站內換頁只接手同網域、同根路徑的連結；`data/`、`assets/`、`admin/` 與檔案連結交給瀏覽器處理。
- 「分享到 LINE」使用 LINE 官方分享網址，不載入第三方程式，CSP 不需放寬。
- 不收錄的頁面不宣告 canonical；GitHub Pages 副本全站 noindex。

**待確認**
- 遠振 `.htaccess` 新增的 `DirectoryIndex`、`ErrorDocument 404`：需在遠振主機實際確認（若出現 500 錯誤，刪除這兩行即可）。
- `robots.txt` 列出 `/admin/`：後台路徑本來就公開在 repo 中，且需 GitHub 權杖才能登入，風險低。

### 2026-12-21：加入 Google Analytics 4

- 第三方程式：只載入 Google Tag Manager 的 gtag.js；啟動程式放在本站 `assets/ga.js`，不使用 inline script，CSP 的 `script-src` 只多允許 `https://www.googletagmanager.com`。
- 只在正式網站載入，GitHub 備份網站與後台不載入；設定正式網址後另以網域比對，其他網域不送資料。
- 驗證：模擬正式網域（含 www）時 gtag 正常載入、dataLayer 含 `config G-XV2TTEFPCB`、CSP 無攔截；其他網域與 GitHub 備份網站不載入。
- 個資：GA 會使用 Cookie 收集瀏覽行為，用途寫在 `/privacy/`。
- 聯絡表單（`/contact/` → `/form/`）：設定檔有 `data_key`、`recaptcha_site_key`、`recaptcha_secret` 才開放。稱呼、聯絡方式、內文以 AES-256-GCM 加密後才存入 `messages`；後台預設隱碼，輸入手機驗證碼才顯示完整內容，查看與匯出都寫入 `audit_log`。防濫用：reCAPTCHA v3（伺服器端驗證）、隱藏欄位、同一 IP 每小時 8 次（只存雜湊，一天後刪除）。
- 每日備份：每次用隨機的 AES-256-GCM 金鑰加密，再用 RSA-OAEP 公鑰包起來；主機沒有私鑰，也打不開自己的備份。備份放在公開目錄之外，不含管理員帳號與驗證碼密鑰。下載用的金鑰只存雜湊，只能讀加密檔，可隨時重新產生。
- 主機通知 GitHub 用的 `github_token` 只放在設定檔，只有 `sake-db` 的 Actions 權限，不能讀寫程式碼或 Secrets；後台、紀錄與錯誤訊息都不顯示。
- CSP 另外允許 `www.google.com/recaptcha/`、`www.gstatic.com/recaptcha/`，只在訪客開始填表時載入。

## 個人資料（店家登錄 /join/、店家資訊 /shops/）

- 店家登錄（`/join/` → `/form/`）：和聯絡表單共用加密、reCAPTCHA 與防濫用。申請進後台收件匣，不會自動建立店家；管理者輸入驗證碼看過完整資料後才能建立，而且先是「待審核、不公開」。同店名、電話、地址會提醒，資料庫的地址唯一鍵避免建出兩家。未通過的申請保存 6 個月。
- 不公開的店家手機：加密存在 `shop_private`，`shops.phone` 留空；後台只顯示末 3 碼，輸入驗證碼才看得到，查看會寫入 `audit_log`。
- 送出按鈕上方有告知小字並連到隱私權說明；店家登錄另外要求勾選「店家負責人或經授權」與「同意刊登聲明」。
- 內容清理：移除控制字元、換行與雙向文字控制字元，避免在內容中偽造其他欄位。
- 店家登錄頁停用 Google Analytics（assets/ga.js 與換頁時都會切換）。
- 公開的只有營業資訊；後台與表單都提醒勿填個人手機或住家地址。聯絡人資料不進入 data/shops.json。
- 店家外部連結使用 rel="noopener noreferrer nofollow"；店家可隨時要求更正或下架。
