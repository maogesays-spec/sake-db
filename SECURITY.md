# 資安說明與檢查紀錄

## 架構與攻擊面（2026-12-30 更新）

正式網站在遠振 cPanel（Apache／LiteSpeed＋PHP＋MySQL），GitHub Pages 只是不收錄的備份副本。程式用原生 PHP 與原生 JavaScript，沒有使用框架，所以框架原本內建的防護都由本站自己實作，並用自動測試確認。

| 部分 | 對外入口 | 防護 |
|---|---|---|
| 前台網站 | 靜態 HTML＋`app.js` | 所有資料插入一律跳脫（`esc()`）；CSP `script-src 'self'`；網址只接受 `https://` 或站內路徑 |
| 後台 `/manage/` | `index.php`（其餘檔案由 `.htaccess` 擋下，程式內也再檢查） | 帳密＋兩步驟驗證（TOTP）；登入失敗次數限制；所有 POST 檢查 CSRF token；session cookie `Secure`、`HttpOnly`、`SameSite=Strict`、路徑限 `/manage/`；後台 CSP 不允許外部與內嵌腳本 |
| 自動化介面 | `manage/export.php`、`import.php`、`backup-files.php` | 需要 Header 金鑰（`hash_equals` 比對雜湊），錯誤時延遲回應；沒設定金鑰時回 404 |
| 公開表單 | `/form/`（聯絡、店家登錄、拍酒標） | 檢查來源網站（Origin）；reCAPTCHA；每 IP 與全站每日上限；IP 只存雜湊；照片不存檔 |
| API | `/api/` | 金鑰只存 SHA-256 雜湊；只輸出公開資料 |
| LINE webhook | `/api/line.php` | 驗證 LINE 簽章（HMAC-SHA256）；LINE userId 只存雜湊；精確座標不寫紀錄 |
| AI 功能（拍酒標、拍照建檔、問毛哥） | 經由上面的表單、後台、LINE | 後台開關預設關閉；每日與每人上限；照片不留存；紀錄不記是誰 |
| 共用程式 `inc/`、資料 `api/_data/` | 不對外 | `.htaccess` 全部拒絕；目錄不列出清單 |

**資料庫**：一律用 PDO prepared statement；少數動態的資料表名稱只取自程式內的固定清單。

**檔案上傳**：只收 JPG／PNG／WebP，伺服器重新壓成 JPG（去掉拍攝地點等 EXIF），存在 `uploads/`。

## 金鑰與設定檔放在哪裡

| 金鑰 | 位置 | 不會出現在 |
|---|---|---|
| 資料庫帳密、`data_key`、`sync_key`、`github_token` 等 | 遠振主機上的 `sakego-config.php`，放在網站根目錄的上一層，網址打不到 | GitHub（`.gitignore` 排除） |
| Anthropic API 金鑰 | GitHub Secret `ANTHROPIC_API_KEY`，部署時寫入主機 `inc/ai-secret.php`（`inc/` 網址打不到） | repo、建置產物（artifact） |
| LINE Channel Secret／Access Token | GitHub Secrets，部署時寫入主機 `api/_data/line-secrets.php` | repo、建置產物 |
| FTP 帳密 | GitHub Secrets | repo |
| 備份私鑰 | 只在管理者自己的電腦 | 主機、repo |

部署流程：建置（產生網站、存成 artifact）→ 部署（下載 artifact，**這時才**寫入 LINE 與 AI 金鑰檔，直接用 FTP 上傳）。金鑰檔不會存回 artifact。repo 是公開的，artifact 任何 GitHub 使用者都能下載（保存 1 天），裡面只有公開資料與程式。

## 帳號安全（請 repo 擁有者確認）

- [ ] GitHub 帳號開啟兩步驟驗證（2FA）
- [ ] 遠振 cPanel 帳號使用強密碼並開啟兩步驟驗證
- [ ] GitHub Secrets 只有 repo 擁有者能修改
- [ ] 主機 PHP 版本保持在仍有安全更新的版本（目前程式需要 8.1 以上）
- [ ] Claude GitHub App 只授權本 repo

## 舊架構（2026-12 中以前）

最早是 GitHub Pages 靜態網站加 Sveltia CMS（`admin/`，用 GitHub 權杖登入），沒有伺服器與資料庫。下面的檢查紀錄有部分是那個時期的。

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

## 2026-12-30：完整檢查（原生 PHP 架構、AI 功能、酒結び匯入之後）

| 項目 | 方法 | 結果 |
|---|---|---|
| 設定檔或金鑰放進 GitHub | 所有分支與整個 git 歷史：檔名（config、.env、.pem、.sql、.zip、備份）與內容（資料庫密碼、Anthropic、GitHub、LINE、FTP、私鑰的格式） | 0 筆；出現的都是測試程式產生的假金鑰 |
| 建置產物（artifact）含金鑰 | 檢查部署流程寫入金鑰的時間點 | 金鑰在下載 artifact 之後才寫入，不在 artifact 裡 |
| 從網址讀取敏感檔案 | 實際連線正式網站：`sakego-config.php`、`inc/ai-secret.php`、`inc/db.php`、`api/_data/line-secrets.php`、`.env`、`.git/config`、`manage/data.php` 等 | 全部 403 或 404 |
| 目錄列出清單 | `data/`、`inc/`、`uploads/`、`api/_data/`、`data/guide-preview/` | 全部 403 |
| 自動化介面沒有金鑰 | `manage/export.php`、`import.php`、`backup-files.php` | 401 |
| 危險函式 | `eval`、`exec`、`system`、`unserialize`、`extract` 等 | 0 處 |
| 動態載入檔案 | `include`／`require` 帶變數 | 都是程式內固定路徑 |
| SQL 字串拼接 | 檢查所有 `query`／`exec`／`prepare` | 只有固定清單的資料表名稱與已轉整數的編號 |
| 後台 session | cookie 設定 | `Secure`、`HttpOnly`、`SameSite=Strict`、路徑 `/manage/` |
| 訪客 IP | 每人上限的 IP 判斷 | 只在連線來自 Cloudflare 網段時才採用 `CF-Connecting-IP`，無法偽造 |

**建議（低風險，未變更）**
1. `form/adtest.php`：廣告安全設定的試驗頁，參數都有驗證、不收錄。試驗結束後可以刪除（同時刪掉 `tests/admin.mjs` 的對應測試）。
2. 專欄草稿的預覽檔 `data/guide-preview/{id}.json` 在正式網站上可以讀取，但檔名是 12 位隨機碼、目錄不能列出，猜不到。
3. 暫存酒結び原始資料的 `musubi-fetch` 分支已經不需要，請在 GitHub 刪除（資料本身是 CC BY 4.0 公開資料）。

