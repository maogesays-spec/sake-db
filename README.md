# 杉玉錄｜日本酒銘柄總覽

毛哥說的日本酒資料庫。
依「地區 → 酒造 → 銘柄」整理的日本清酒資料庫，資料來自 [さけのわデータ](https://muro.sakenowa.com/sakenowa-data/)。純靜態網站，不需要後端。

## 開始

```bash
node scripts/fetch-data.mjs   # 下載 7 個 Sakenowa API 到 data/（Node 18+）
npx serve .                   # 或 python3 -m http.server
```

讀取順序：`data/*.json` → 直接呼叫 Sakenowa API → 頁面上拖曳 JSON 檔。

## 頁面

| 路徑 | 內容 |
|---|---|
| `#` | 47 都道府縣磚塊地圖（依銘柄數上色）、全國前十、九大地方名錄 |
| `#area-ID` | 縣內銘柄排名、縣內酒造排名、可篩選的酒造名錄 |
| `#brewery-ID` | 酒造的所有銘柄（直書酒標卡＋風味圖） |
| `#brand-ID` | 排名、人氣分數、六軸風味圖、風味標籤、得獎紀錄、同酒造銘柄 |
| `#ranking` | 全國 100／九大地方／單一縣的銘柄排名與酒造排名 |
| `#awards` | 得獎銘柄列表，可依賽事篩選，並統計得獎最多的縣 |

**酒造排名**是推算出來的：取旗下銘柄在 Sakenowa 排名中的最高分，同分時比較上榜銘柄數。

## 得獎資料

Sakenowa 不含得獎資料，請自行整理到 `data/awards.json`：

```json
[
  { "brand": "銘柄名", "brewery": "酒造名", "competition": "IWC", "year": 2025,
    "award": "Gold", "category": "純米吟醸", "source": "https://…" }
]
```

比對順序：`brandId` → 酒造名（自動去除「株式会社」等）＋`prefecture` → 同縣唯一同名銘柄。選填欄位：`product`（商品名）、`note`（來源可信度說明，會以紅字顯示）。建議來源：全國新酒鑑評會（酒類總合研究所）、IWC SAKE 部門、Kura Master、全米日本酒歓評会。

## 部署

整個資料夾可直接放上 GitHub Pages、Netlify、Cloudflare Pages。可設定排程每月執行 `fetch-data.mjs`，排名就會跟著 Sakenowa 每月更新。

## 繁體中文

`fetch-data.mjs` 下載資料後，用 OpenCC（日文新字體→台灣繁體）為縣名、酒造、銘柄加上 `zh` 欄位，風味標籤另有中文對照表。網站顯示 `zh`，搜尋同時比對日文與繁體；「御、峯、桝、岳」保留原字。

## 銘柄圖片與介紹

每個銘柄頁都有依資料自動產生的介紹（產地、排名、風味、標籤、得獎、同酒造銘柄）。人工整理的圖片與介紹放在 `data/brands-extra.json`：

```json
[
  { "brandId": 123, "image": "https://…/label.jpg", "imageCredit": "酒造官網",
    "description": "人工撰寫的介紹", "source": "https://…" }
]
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
