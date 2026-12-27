# 杉玉錄｜日本酒銘柄總覽

毛哥說的日本酒資料庫。
依「地區 → 酒造 → 銘柄」整理的日本清酒資料庫，資料來自 [さけのわデータ](https://muro.sakenowa.com/sakenowa-data/)。純靜態網站，不需要後端。

## 開始

```bash
npm ci
npm run data    # 下載 Sakenowa 資料到 data/（Node 22+）
npm run build   # 產生網站到 _site_cpanel/（每頁預先輸出 HTML）
npm start       # 本機預覽 http://localhost:3000
```

網站以 `index.html` 為範本，建置時用 jsdom 執行 `app.js`，替每個縣、酒造、有內容的銘柄輸出完整 HTML（含標題、描述、canonical、Open Graph、JSON-LD），並產生 `sitemap.xml`、`robots.txt`、`llms.txt`。沒有預先產生的頁面由 `404.html` 載入後即時顯示（標記 noindex）。

## 頁面

| 路徑 | 內容 |
|---|---|
| `/` | 47 都道府縣磚塊地圖（依銘柄數上色）、全國前十、九大地方名錄 |
| `/area/ID/` | 縣內銘柄排名、縣內酒造排名、可篩選的酒造名錄 |
| `/brewery/ID/` | 酒造的所有銘柄（直書酒標卡＋風味圖） |
| `/brand/ID/` | 排名、人氣分數、六軸風味圖、風味標籤、得獎紀錄、同酒造銘柄 |
| `/ranking/` | 全國 100／九大地方／單一縣的銘柄排名與酒造排名 |
| `/awards/` | 得獎銘柄列表，可依賽事篩選，並統計得獎最多的縣 |

**酒造排名**是推算出來的：取旗下銘柄在 Sakenowa 排名中的最高分，同分時比較上榜銘柄數。

## 得獎資料

Sakenowa 不含得獎資料，請自行整理到 `data/awards.json`：

```json
{
  "awards": [
    { "brand": "銘柄名", "brewery": "酒造名", "competition": "IWC", "year": 2025,
      "award": "Gold", "category": "純米吟醸", "source": "https://…" }
  ]
}
```

比對順序：`brandId` → 酒造名（自動去除「株式会社」等）＋`prefecture` → 同縣唯一同名銘柄。選填欄位：`product`（商品名）、`note`（來源可信度說明，會以紅字顯示）。建議來源：全國新酒鑑評會（酒類總合研究所）、IWC SAKE 部門、Kura Master、全米日本酒歓評会。

## 部署

整個資料夾可直接放上 GitHub Pages、Netlify、Cloudflare Pages。可設定排程每月執行 `fetch-data.mjs`，排名就會跟著 Sakenowa 每月更新。

## 繁體中文

`fetch-data.mjs` 下載資料後，用 OpenCC（日文新字體→台灣繁體）為縣名、酒造、銘柄加上 `zh` 欄位，風味標籤另有中文對照表。網站顯示 `zh`，搜尋同時比對日文與繁體；「御、峯、桝、岳」保留原字。

## 銘柄圖片與介紹

每個銘柄頁都有依資料自動產生的介紹（產地、排名、風味、標籤、得獎、同酒造銘柄）。人工整理的圖片與介紹放在 `data/brands-extra.json`：

```json
{
  "items": [
    { "brandId": 123, "image": "https://…/label.jpg", "imageCredit": "酒造官網",
      "description": "人工撰寫的介紹", "source": "https://…" }
  ]
}
```

圖片請使用有權使用的來源（酒造授權、自行拍攝、或可商用授權），並填寫 `imageCredit`。

## 廣告版位

所有廣告都寫在 `data/ads.json`，改這個檔案就能換廣告，不用動程式。沒有填的版位會顯示「廣告位招募中」。

| 版位 | 欄位 | 建議圖片尺寸 | 出現位置 |
|---|---|---|---|
| 首頁輪播 | `carousel` | 1600×600（重要文字放中間，手機會裁切兩側） | 首頁最上方，與網站精選內容交錯 |
| 側欄 | `rail`（第 1 個 300×250、第 2 個 300×600） | 300×250、300×600 | 銘柄、酒造、地區、搜尋頁右側；手機版移到內容下方 |
| 橫幅 | `banner` | 970×90 | 排名頁、得獎頁上方 |

```json
{
  "contact": { "email": "ads@example.com", "url": "" },
  "carousel": [
    { "image": "https://…/banner.jpg", "href": "https://商家網址", "advertiser": "商家名稱", "title": "替代文字" }
  ],
  "rail": [
    { "image": "data/ads/shop-300x250.jpg", "href": "https://…", "advertiser": "商家名稱" },
    { "title": "純文字廣告標題", "text": "說明", "cta": "立即選購", "href": "https://…", "advertiser": "商家名稱" }
  ],
  "banner": []
}
```

- 圖片可以放在 `data/ads/` 資料夾（寫 `data/ads/檔名.jpg`），或填 `https://` 網址。
- 每個版位都會自動加上「廣告」標示和菸酒管理法要求的警語：「禁止酒駕　飲酒過量，有害健康　未滿十八歲禁止飲酒」。廣告圖片本身也建議放上警語。
- 廣告連結會加上 `rel="sponsored"`，並在新分頁開啟。

## 後台（上傳資料）

網址：`https://maogesays-spec.github.io/sake-db/admin/`

後台使用 [Sveltia CMS](https://github.com/sveltia/sveltia-cms)（MIT 授權），程式檔放在本站 `admin/vendor/`，不從外部 CDN 載入。可以編輯：

- **廣告**：首頁輪播、側欄、橫幅、刊登洽詢資訊（`data/ads.json`）
- **得獎紀錄**（`data/awards.json`）
- **銘柄圖片與介紹**（`data/brands-extra.json`）
- 上傳的圖片存在 `data/uploads/`

按下儲存後，後台會直接 commit 到 `main`，自動觸發發布，約 1～2 分鐘後網站更新。

### 登入方式：GitHub 精細權杖

1. 到 GitHub → Settings → Developer settings → Personal access tokens → **Fine-grained tokens** → Generate new token
2. **Repository access** 選 *Only select repositories* → `maogesays-spec/sake-db`
3. **Permissions** → Repository permissions → **Contents: Read and write**（其他都不要開）
4. **Expiration** 建議 90 天，到期再重新產生
5. 打開後台，選 **Sign In Using Access Token**，貼上權杖

權杖只會存在你自己這台電腦的瀏覽器裡。不要把權杖貼到任何其他地方，也不要存進 repo。用完可以按後台右上角登出；懷疑外洩時，立刻到 GitHub 刪除該權杖。

## 資安

詳見 [SECURITY.md](SECURITY.md)。`.github/workflows/security.yml` 會在每次修改與每週一自動掃描。

## SEO、AEO、GEO

- **正式網址**：在後台「網站設定」填入遠振的網域（`siteUrl`）。設定後才會產生 canonical、og:url、sitemap.xml、robots.txt、llms.txt。
- **GitHub Pages 副本**：全站 `noindex`，canonical 指向遠振，避免重複內容。
- **收錄範圍**：縣、酒造、有排名／得獎／風味資料／人工介紹的銘柄；其他銘柄 `noindex`，補上內容後自動開放。
- **結構化資料**：WebSite（含站內搜尋）、Organization（毛哥說，sameAs 列出社群）、BreadcrumbList、Product（銘柄）、Organization（酒造）。不把 Sakenowa 分數標成 aggregateRating（Google 規定評分須來自本站使用者）。
- **AI 爬蟲**：robots.txt 明確允許 OAI-SearchBot、ChatGPT-User、PerplexityBot、ClaudeBot、Claude-SearchBot 等。
- **社群與 LINE**：在後台填寫；頁尾顯示社群連結與「LINE 加入好友」，銘柄頁有「分享到 LINE」（官方分享網址，不載入 LINE 程式）。

上線後請到 Google Search Console 與 Bing Webmaster Tools 驗證網域並提交 `sitemap.xml`。

## 飲酒警語（菸酒管理法第 37 條、施行細則第 11 條）

- 警語「禁止酒駕　飲酒過量，有害健康」出現在：每頁底部（捲動時固定在畫面下方）。
- 首頁輪播、側欄與橫幅廣告不另加警語（經營者決定）：刊登酒類廣告時，警語須做在廣告圖片內，且符合下列比例。
- 規定：警語區塊 ≥ 版面 10%（連續獨立），文字面積 ≥ 警語底色 1/2，顏色與底色對比。
- `app.js` 的 `fitWarn()` 依版面寬度自動選擇一行或兩行，算出字級與高度；文字面積以每字 1em×1em、不含空白保守計算。
- 部署前 `scripts/check-warnings.cjs` 會用瀏覽器在 4 種螢幕尺寸量測所有警語，任何一處不合格，部署就會中止。
- 「未滿十八歲禁止飲酒」非法定必要警語，放在頁尾一般文字，以免壓縮法定警語的字級。

本機檢查：

```bash
npm run build
node scripts/serve-static.cjs _site_cpanel / 4173 &
node scripts/check-warnings.cjs http://localhost:4173/
```

## Google Analytics

- 評估 ID 在後台「網站設定」的 `gaId`（目前 `G-XV2TTEFPCB`）。
- 只在正式網站（遠振）載入：`assets/ga.js` 由 `build-site.mjs` 插入，GitHub 備份網站不插入；設定了 `siteUrl` 後，只在該網域（含 www）送資料。
- 站內換頁靠 GA4「加強型評估」的「根據瀏覽器記錄事件的網頁變更」記錄，請保持勾選。
- CSP 只額外允許 `www.googletagmanager.com`（script、connect）、`*.google-analytics.com`、`*.analytics.google.com`（connect）。

## Google AdSense（準備中，還沒載入廣告）

- 發布商 ID 在後台「網站設定」填寫（`adsenseId`，`pub-` 加 16 個數字），不要寫進 repo。
- 有填時，正式網站會產生 `ads.txt` 與 `google-adsense-account` 驗證標籤；清空後，下次發布就移除。
- 廣告程式需要先調整 CSP，試驗通過後才會加入。

## 廣告擴充（多則輪播、指定投放、贊助卡片）

| 欄位（data/ads.json） | 位置 | 說明 |
|---|---|---|
| `carousel` | 首頁輪播 | 不限數量，與網站精選交錯；只放全站廣告 |
| `railTop` | 側欄上方 300×250 | 可多則，每次打開頁面隨機顯示一則 |
| `railBottom` | 側欄下方 300×600 | 同上 |
| `banner` | 排名頁、得獎頁上方 970×90 | 同上 |
| `sponsors` | 銘柄頁、酒造頁的贊助卡片 | 例：推薦購買通路；可選擇附上法定警語（預設附上） |

**指定投放**：每則廣告可填 `areaIds`、`breweryIds`、`brandIds`（逗號分隔的編號，編號看網址 `/area/15/`、`/brewery/397/`、`/brand/4261/`）。三項都空白＝全站。
挑選順序：指定這支銘柄 ＞ 這間酒造 ＞ 這個縣 ＞ 全站廣告；同一層隨機。

## IndexNow（通知 Bing／ChatGPT 等搜尋引擎）

- 建置時產生金鑰檔 `/f11a78d7e823e5165ef1948f20a494c1.txt`（依協定公開，不是密碼）與 `indexnow-pages.json`（各頁內容指紋）。
- 部署到遠振後，`scripts/indexnow.mjs` 比對上一版指紋，只把內容有變的頁面送到 `api.indexnow.org`（Bing、Yandex、Naver、Seznam 共用）。
- 送出失敗只會在 Actions 顯示警告，不影響部署。

## 隱私權說明、廣告合作、部署速度

- `/privacy/`：隱私權說明（表單資料、Google Analytics、Cookie、停用方式、聯絡方式）。內容寫在 `app.js` 的 `pagePrivacy()`，修改後請更新「最後更新」日期。
- `/advertise/`：廣告合作頁，列出各版位尺寸、指定投放與酒類廣告警語規定；洽詢 email 來自後台「廣告版位 → 刊登洽詢」，LINE 來自網站設定。空的廣告位都連到這頁。
- 頁尾有這兩頁的連結。
- **版本號依檔案內容計算**（`styles.css`、`app.js`、`assets/ga.js` 的雜湊）：內容沒變的頁面每次建置都一模一樣，遠振只會上傳真正有改的檔案。部署版本看 `/version.txt`。

## 排名延伸（名次升降、縣別實力、全國酒造排名）

- Sakenowa 的**全國排名（前 100）與各縣排名（縣內前 50）是分開計算的**，同一支酒在兩邊的分數不同、順序也可能顛倒，所以不能把分數合併成「全國完整排名」。網站只使用各自榜單內的名次。
- **名次升降**：`scripts/rank-history.mjs` 在每次建置前取回正式網站上的排名；月份不同就存成 `data/rankings-prev.json`（上個月）。網站據此顯示 ▲▼、NEW，以及「本月升降」分頁。第一次跨月更新後才會出現。
- **縣別實力**：各縣在全國前 100 名的銘柄數與最佳名次，加上各縣冠軍（縣內第 1 名）。
- **全國酒造排名**：依旗下銘柄在全國前 100 名中的最佳名次；單一縣的酒造排名依縣內名次。

## 台灣店家（在台灣哪裡買）

- 後台「台灣店家」→ 每家店填一次：店名、類型（酒舖／網路商店／餐廳・居酒屋／進口商・代理商）、縣市、地址、網址、電話、備註、**有賣的銘柄編號**（逗號分隔）。資料存在 `data/shops.json`。
- 銘柄頁「在台灣哪裡買」自動列出有賣這支酒的店家（地圖導航、店家網站、撥打電話）；沒有收錄時提供 Google 搜尋連結。
- `/shops/`：依縣市列出全部店家與各店有賣的銘柄；導覽列有「店家」。

## 酒款排名（毛哥說評分、得獎酒款）

- Sakenowa 只有品牌層級（例：十四代）的排名，沒有單一酒款（例：十四代 龍泉）的資料，所以酒款排名使用自己的資料。
- 後台「酒款評分」→ `data/sakes.json`：酒款編號（自己編的流水號，會成為網址 `/sake/1/`，不可重複、不要再改）、所屬品牌編號、酒款名、特定名稱、毛哥評分（0–100）、精米步合、參考價格、品飲日期、品飲筆記、照片、影片連結。
- 每支酒款有自己的頁面（含 Product＋Review 結構化資料）；品牌頁列出評過的酒款；排名頁「酒款評分」分頁依分數排序。
- 「得獎酒款」分頁：依 `awards.json` 的酒款名稱，按獎項等級（國際賽最高獎 → 部門首獎 → 金獎）與年份排序。

## 銘柄編號查詢、店家登錄

- `/lookup/`：輸入酒名（中文、日文）或酒造名搜尋，點選多支後「複製編號」，貼到後台任何「編號」欄位。後台欄位說明都附上這個網址。
- `/join/`：免費刊登說明與申請表。送出後進後台「聯絡訊息」（種類：店家刊登），由管理者看過後按「建立店家」，先是待審核、不公開。表單沒有開放或送不出去時，才顯示 Email、複製、LINE。
- 兩頁都不讓搜尋引擎收錄。

## 杉玉錄 API（LINE 官方帳號、Meta Muse）

- 毛哥說 LINE 官方帳號自動回覆（排名、配餐、銘柄、新手、送禮、哪裡買、傳位置找附近店家）：`api/line.php`，設定見 [docs/LINE.md](docs/LINE.md)
- 完整說明與範例回傳：[docs/API.md](docs/API.md)；OpenAPI 規格：`https://www.sakego.com.tw/api/openapi.json`
- 程式：`api-src/index.php`（PHP 7.4 以上，唯讀、不連資料庫）；資料由 `scripts/build-api.mjs` 在部署時產生（`build-site.mjs --api`，只有遠振正式網站）
- 端點：`/api/brands/search`、`/api/brands/{id}`、`/api/ranking`、`/api/pairing`、`/api/breweries/search`、`/api/awards`、`/api/regions/{region}/brands`
- 金鑰：`data/api-keys.json` 只存 SHA-256 雜湊；配餐規則表在 `scripts/build-api.mjs` 的 `FOODS`
- 排名歷史：`scripts/rank-history-archive.mjs` 每次部署把本月排名加入 `data/rankings-history.json`（從正式網站取回後累積）
- 服務條款：`/terms/`（Muse 連接器申請需要）

## 人氣代表酒款、毛哥評分開關

- 排名頁「人氣代表酒款」：Sakenowa 全國人氣前 20 名（品牌），每個品牌搭配一支代表酒款。後台「酒款評分」勾選「代表酒款」指定；沒勾就用評分最高（評分關閉時用最先填）的那支。
- 後台「網站設定」→「顯示毛哥評分」（預設關閉）：關閉時網站、搜尋結構化資料與 API 都不顯示酒款分數，後台資料保留。

## 店家付費版位、找離我最近的店

- 後台「台灣店家」每家店：上架開關、開始／結束日期、版位等級（免費／推薦／精選）、排序、一句介紹、照片、座標。
- 後台「店家版位方案與價格」：方案與價格（勾選顯示才會出現在「廣告合作」「店家登錄」頁）、附近範圍（公里）。
- 付費版位自動標示「贊助」並附飲酒警語；API 回傳 `tier`、`sponsored`。
- 單支銘柄的順序：後台「哪裡買排序」選銘柄，填順序（小的在前）、勾「贊助」，只影響那一支酒。排列：贊助 → 有填順序 → 原規則；都沒設定時和以前一樣。欄位在 `shop_brands` 的 `sort_order`、`sponsored`。
- 排序規則有兩份，要一起改：`app.js` 的 `brandShopSort()` 與 `hosting/inc/source.php` 的 `shop_sort()`。
- 「📍 找離我最近的店」：瀏覽器同意定位後在本機計算距離（不傳主機、不記錄）；附近範圍內的付費店家優先。API：`/api/shops/nearby`。
- 主機 Permissions-Policy 改為 `geolocation=(self)`（只允許本站使用定位）。

## 每日加密備份

- 主機的 Cron 每天執行 `hosting/inc/backup-run.php`：匯出資料庫 → gzip → 加密 → 存到網站資料夾上一層的 `sakego-backups/`，保留 7 天。失敗時不刪舊檔；超過 48 小時沒有新備份，後台選單會出現「!」。
- 鑰匙：後台「備份與匯出」在瀏覽器產生 RSA-4096，私鑰只下載給管理者，主機只存公鑰。檔案格式寫在 `hosting/inc/backup.php` 開頭。
- 取回：`/manage/backup-files.php`（Header `X-Backup-Key`），只給加密過的檔案；金鑰由後台「產生連線檔」取得，主機只存雜湊。
- 打開：`hosting/manage/backup-open.html` 可離線使用，解出的 SQL 可匯入原資料庫，也可匯入全新的空資料庫（之後要重新建立管理員）。
- 測試：`tests/backup.mjs` 會實際加密、解開、還原到空資料庫並逐表比對。

## 網站自動更新

- 主機的 Cron 每 10 分鐘執行 `hosting/inc/notify-run.php`：資料庫版本和 `data/db-rev.txt` 不同時，請 GitHub 執行 `db-watch.yml`，由它決定是否重新發布。同一份變動 30 分鐘內只通知一次。
- 設定檔 `github_token`：Fine-grained token，只選 `sake-db`、權限只給 Actions（Read and write）。沒有設定或失效時，仍有 GitHub 自己的排程當備援。
- 狀態與手動通知：後台「備份與匯出」→「網站自動更新」。

## 上架開關與起訖日期（店家、所有廣告）

- 店家與每一則廣告（輪播、側欄、橫幅、贊助卡片）都有「上架」開關與「開始日期」「結束日期」（台灣日期，含當天）。
- 關閉、還沒開始或已經結束的項目，網站與 API 都不顯示。
- 部署排程每天台灣時間 00:07 自動更新一次，讓到期的項目準時從預先產生的頁面與 API 中移除；訪客瀏覽器也會依當天日期即時判斷。

## 專欄／指南（/guide/）

- 後台「專欄／指南」：每篇文章一個檔案 `data/guides/編號.md`（Markdown＋欄位），撰稿與發布說明見 `docs/GUIDE.md`。
- `scripts/build-guides.mjs`：Markdown → 過濾後的 HTML（DOMPurify 白名單）、目錄錨點、`[[銘柄]]`／`[[榜單]]` 短碼、WebP、1200×630 分享圖、預覽頁與發布前檢查、舊網址 301 轉址（部署時取回正式網站的 `data/guides.json`、`data/guide-redirects.json` 比對）。
- 頁面：列表、分類、文章（Article／FAQPage／BreadcrumbList／ItemList 結構化資料）、預覽（noindex，robots 禁止）。sitemap 以最後更新日為 lastmod；llms.txt 列出全部文章。
- 銘柄新增「台灣參考價格帶」「台灣入手難度」（不放購買連結）；銘柄頁顯示相關專欄；首頁顯示最新 3 篇；排名頁連到 `best-sake-2026`（發布後）。
