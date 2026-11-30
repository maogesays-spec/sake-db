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
