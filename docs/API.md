# 杉玉錄 API 文件（v1）

給 LINE 官方帳號 webhook、Meta Muse 等外部程式查詢杉玉錄的銘柄、排名、配餐資料。

- 網址：`https://www.sakego.com.tw/api`
- 機器可讀規格（OpenAPI 3.1，Muse 申請時填這個網址）：`https://www.sakego.com.tw/api/openapi.json`（不需金鑰）
- 全部 `GET`，回傳 UTF-8 JSON
- 驗證：Header 帶 `X-API-Key: <金鑰>`，缺少或錯誤回 `401`
- 每筆資料都有 `url` 欄位（杉玉錄對應頁面）
- 查不到資料時回 `{"results": []}`（HTTP 200），不回 404
- 快取：同樣的查詢 1 小時內直接回傳快取（回應 Header `X-Cache: HIT`，`Cache-Control: private, max-age=3600`）
- 頻率限制：每把金鑰每分鐘 120 次，超過回 `429`（Header `Retry-After: 60`）
- 資料每次網站部署時更新：Sakenowa 人氣排名、風味每月更新；得獎、毛哥說評分、店家在後台存檔後約數分鐘更新

## 欄位說明

| 欄位 | 說明 |
|---|---|
| `score`、`rank` | Sakenowa 使用者打卡的人氣分數（約 3.5～4.5）與全國排名（只有前 100 名有 `rank`） |
| `area_rank` | 縣內排名 |
| `maoge_score` | 毛哥說親自品飲的 100 分制評分（取該品牌評過酒款的最高分；沒評過為 `null`） |
| `flavor_chart` | 六軸風味 0～1：floral 華麗、mellow 芳醇、heavy 厚重、mild 沉穩、dry 辛口、light 輕快 |
| `name_ja`、`name_zh` | 日文原名、繁體中文 |

## 錯誤格式

```json
{"error": {"code": "invalid_api_key", "message": "請在 Header 帶入有效的 X-API-Key"}}
```

| HTTP | code | 情況 |
|---|---|---|
| 401 | `invalid_api_key` | 沒帶或帶錯金鑰 |
| 405 | `method_not_allowed` | 不是 GET |
| 429 | `rate_limited` | 每分鐘超過 120 次 |
| 404 | `not_found` | 沒有這個 API 路徑（查不到資料不會回 404） |

---

## 1. 搜尋銘柄　`GET /brands/search`

用中文（繁體、簡體）、日文漢字或酒造名搜尋，支援模糊比對（錯字、少字）與「品牌名＋酒款名」（例：`十四代龍泉` 會找到十四代）。目前不支援用假名讀音（例：だっさい）搜尋，因為資料沒有讀音。

| 參數 | 必填 | 說明 |
|---|---|---|
| `q` | 是 | 關鍵字，最多 50 字 |
| `limit` | 否 | 1～20，預設 5 |

```bash
curl -H "X-API-Key: $SAKEGO_KEY" "https://www.sakego.com.tw/api/brands/search?q=獺祭&limit=2"
```

範例回傳（`fuzzy: true` 表示沒有完全符合、改用模糊比對）：

```json
{
  "query": "獺祭",
  "fuzzy": false,
  "results": [
    {
      "id": 887,
      "name_ja": "獺祭",
      "name_zh": "獺祭",
      "brewery": {
        "id": 679,
        "name_ja": "獺祭",
        "name_zh": "獺祭",
        "url": "https://www.sakego.com.tw/brewery/679/"
      },
      "prefecture": {
        "id": 35,
        "name_ja": "山口県",
        "name_zh": "山口縣",
        "url": "https://www.sakego.com.tw/area/35/"
      },
      "flavor_tags": [
        "穩定",
        "果香",
        "氣泡感",
        "甘味",
        "華麗",
        "鮮味"
      ],
      "rank": 13,
      "score": 4.029,
      "maoge_score": null,
      "url": "https://www.sakego.com.tw/brand/887/"
    }
  ]
}
```

查不到時：

```json
{
  "query": "完全找不到",
  "fuzzy": false,
  "results": []
}
```

## 2. 銘柄完整資料　`GET /brands/{id}`

銘柄、酒造、縣、風味標籤、風味圖、人氣排名、得獎紀錄、毛哥說評過的酒款（`maoge_reviews`；每支酒款的 `id` 是字串，格式為銘柄 6 位＋流水號 3 位，例 `"003338-001"`，`jan` 為 JAN 條碼或 null）、適合配餐（依風味圖推算）、台灣哪裡買（`where_to_buy_tw`）。查不到回 `{"results": []}`。

| 參數 | 說明 |
|---|---|
| `id` | 銘柄編號（用搜尋取得，也就是杉玉錄網址 `/brand/887/` 的數字） |

```bash
curl -H "X-API-Key: $SAKEGO_KEY" "https://www.sakego.com.tw/api/brands/887"
```

範例回傳：

```json
{
  "results": [
    {
      "id": 887,
      "name_ja": "獺祭",
      "name_zh": "獺祭",
      "brewery": {
        "id": 679,
        "name_ja": "獺祭",
        "name_zh": "獺祭",
        "url": "https://www.sakego.com.tw/brewery/679/"
      },
      "prefecture": {
        "id": 35,
        "name_ja": "山口県",
        "name_zh": "山口縣",
        "url": "https://www.sakego.com.tw/area/35/"
      },
      "flavor_tags": [
        "穩定",
        "果香",
        "氣泡感",
        …
      ],
      "rank": 13,
      "score": 4.029,
      "maoge_score": null,
      "url": "https://www.sakego.com.tw/brand/887/",
      "area_rank": 1,
      "description": "",
      "flavor_chart": {
        "floral": 0.496,
        "mellow": 0.515,
        "heavy": 0.252,
        "mild": 0.4,
        "dry": 0.228,
        "light": 0.461,
        "labels_zh": {
          "floral": "華麗",
          "mellow": "芳醇",
          "heavy": "厚重",
          "mild": "沉穩",
          "dry": "辛口",
          "light": "輕快"
        },
        "scale": "0～1"
      },
      "awards": [],
      "maoge_reviews": [],
      "pairing": [
        {
          "food": "壽喜燒",
          "principle": "甜鹹醬汁與牛肉，配帶米甜與旨味的芳醇酒；清湯鍋則選清爽一點的酒。",
          "temperature": "常溫或溫飲"
        },
        {
          "food": "小籠包",
          "principle": "肉汁與麵皮的甘甜，配旨味飽滿、口感圓潤的純米酒。",
          "temperature": "常溫或微溫"
        },
        {
          "food": "烤鴨",
          "principle": "鴨皮的油香與甜醬，配兼具香氣和旨味的酒，用酸度收尾。",
          "temperature": "常溫"
        }
      ],
      "where_to_buy_tw": [],
      "score_note": "score／rank 為 Sakenowa 使用者打卡的人氣分數與全國排名（每月更新）；maoge_score 為毛哥說親自品飲的 100 分制評分"
    }
  ]
}
```

## 3. 人氣排名　`GET /ranking`

Sakenowa 全國人氣排名。不帶 `month` 回最新一期；`available_months` 列出可查的月份（從 API 上線起每月累積）。查無該月回空的 `results`。

| 參數 | 必填 | 說明 |
|---|---|---|
| `month` | 否 | `YYYY-MM`，例 `2026-11` |
| `limit` | 否 | 1～100，預設 20 |

```bash
curl -H "X-API-Key: $SAKEGO_KEY" "https://www.sakego.com.tw/api/ranking?limit=3"
```

範例回傳：

```json
{
  "month": "2026-11",
  "available_months": [
    "2026-11",
    "2026-10"
  ],
  "source": "Sakenowa 全國人氣排名",
  "results": [
    {
      "rank": 1,
      "id": 109,
      "name_ja": "新政",
      "name_zh": "新政",
      "brewery": {
        "id": 76,
        "name_ja": "新政酒造",
        "name_zh": "新政酒造",
        "url": "https://www.sakego.com.tw/brewery/76/"
      },
      "prefecture": {
        "id": 5,
        "name_ja": "秋田県",
        "name_zh": "秋田縣",
        "url": "https://www.sakego.com.tw/area/5/"
      },
      "score": 4.322,
      "url": "https://www.sakego.com.tw/brand/109/"
    },
    {
      "rank": 2,
      "id": 144,
      "name_ja": "十四代",
      "name_zh": "十四代",
      "brewery": {
        "id": 96,
        "name_ja": "高木酒造",
        "name_zh": "高木酒造",
        "url": "https://www.sakego.com.tw/brewery/96/"
      },
      "prefecture": {
        "id": 6,
        "name_ja": "山形県",
        "name_zh": "山形縣",
        "url": "https://www.sakego.com.tw/area/6/"
      },
      "score": 4.14,
      "url": "https://www.sakego.com.tw/brand/144/"
    },
    {
      "rank": 3,
      "id": 1121,
      "name_ja": "仙禽",
      "name_zh": "仙禽",
      "brewery": {
        "id": 1168,
        "name_ja": "せんきん",
        "name_zh": "せんきん",
        "url": "https://www.sakego.com.tw/brewery/1168/"
      },
      "prefecture": {
        "id": 9,
        "name_ja": "栃木県",
        "name_zh": "栃木縣",
        "url": "https://www.sakego.com.tw/area/9/"
      },
      "score": 4.137,
      "url": "https://www.sakego.com.tw/brand/1121/"
    }
  ]
}
```

## 4. 配餐建議　`GET /pairing`

依規則表回傳推薦酒體、酸度、飲用溫度、一句配餐原則與範例銘柄（從有風味圖的人氣銘柄中，挑風味最接近的 5 支、不同酒造）。目前收錄 16 類、約 100 個菜名與別名（薑母鴨、麻油雞、羊肉爐、麻辣鍋、燒肉、牛排、壽司、生魚片、鹽酥雞、臭豆腐、天婦羅、燒鳥、生蠔、滷味、熱炒、小籠包、壽喜燒、火鍋、拉麵、牛肉麵、起司、甜點、沙拉、烤鴨…），支援簡體。查不到菜名時 `matched` 為 `null`，回傳通用原則。

| 參數 | 必填 | 說明 |
|---|---|---|
| `food` | 是 | 菜名，最多 30 字 |

```bash
curl -H "X-API-Key: $SAKEGO_KEY" "https://www.sakego.com.tw/api/pairing?food=薑母鴨"
```

範例回傳：

```json
{
  "food": "薑母鴨",
  "matched": "薑母鴨",
  "body": "濃醇・熟成型（生酛、山廢純米，或熟成酒）",
  "acidity": "中高",
  "temperature": "溫飲（40～50°C）",
  "principle": "麻油與薑的溫熱辛香，配有厚度、帶酸的純米酒溫熱來喝，最能接住油脂與香氣。",
  "examples": [
    {
      "id": 1066,
      "name_ja": "黎明",
      "name_zh": "黎明",
      "url": "https://www.sakego.com.tw/brand/1066/"
    },
    {
      "id": 901,
      "name_ja": "悦凱陣",
      "name_zh": "悅凱陣",
      "url": "https://www.sakego.com.tw/brand/901/"
    },
    {
      "id": 313,
      "name_ja": "田むら",
      "name_zh": "田むら",
      "url": "https://www.sakego.com.tw/brand/313/"
    },
    {
      "id": 830,
      "name_ja": "黒牛",
      "name_zh": "黑牛",
      "url": "https://www.sakego.com.tw/brand/830/"
    },
    {
      "id": 469,
      "name_ja": "天狗舞",
      "name_zh": "天狗舞",
      "url": "https://www.sakego.com.tw/brand/469/"
    }
  ],
  "results": [
    {
      "id": 1066,
      "name_ja": "黎明",
      "name_zh": "黎明",
      "url": "https://www.sakego.com.tw/brand/1066/"
    },
    {
      "id": 901,
      "name_ja": "悦凱陣",
      "name_zh": "悅凱陣",
      "url": "https://www.sakego.com.tw/brand/901/"
    },
    {
      "id": 313,
      "name_ja": "田むら",
      "name_zh": "田むら",
      "url": "https://www.sakego.com.tw/brand/313/"
    },
    {
      "id": 830,
      "name_ja": "黒牛",
      "name_zh": "黑牛",
      "url": "https://www.sakego.com.tw/brand/830/"
    },
    {
      "id": 469,
      "name_ja": "天狗舞",
      "name_zh": "天狗舞",
      "url": "https://www.sakego.com.tw/brand/469/"
    }
  ]
}
```

查不到菜名（回通用原則）：

```json
{
  "food": "牛肉捲餅",
  "matched": "燒肉",
  "body": "芳醇旨口型（純米、生酛）",
  "acidity": "高",
  "temperature": "常溫或微溫（15～40°C）",
  "principle": "油脂豐厚的肉，配旨味強、酸度明顯的純米酒，酸能洗去油膩，旨味和肉汁相互加乘。",
  "examples": [
    {
      "id": 783,
      "name_ja": "奥播磨",
      "name_zh": "奧播磨",
      "url": "https://www.sakego.com.tw/brand/783/"
    },
    {
      "id": 469,
      "name_ja": "天狗舞",
      "name_zh": "天狗舞",
      "url": "https://www.sakego.com.tw/brand/469/"
    },
    {
      "id": 3668,
      "name_ja": "大治郎",
      "name_zh": "大治郎",
      "url": "https://www.sakego.com.tw/brand/3668/"
    },
    {
      "id": 12119,
      "name_ja": "農口尚彦研究所",
      "name_zh": "農口尚彥研究所",
      "url": "https://www.sakego.com.tw/brand/12119/"
    },
    {
      "id": 830,
      "name_ja": "黒牛",
      "name_zh": "黑牛",
      "url": "https://www.sakego.com.tw/brand/830/"
    }
  ],
  "results": [
    {
      "id": 783,
      "name_ja": "奥播磨",
      "name_zh": "奧播磨",
      "url": "https://www.sakego.com.tw/brand/783/"
    },
    {
      "id": 469,
      "name_ja": "天狗舞",
      "name_zh": "天狗舞",
      "url": "https://www.sakego.com.tw/brand/469/"
    },
    {
      "id": 3668,
      "name_ja": "大治郎",
      "name_zh": "大治郎",
      "url": "https://www.sakego.com.tw/brand/3668/"
    },
    {
      "id": 12119,
      "name_ja": "農口尚彦研究所",
      "name_zh": "農口尚彥研究所",
      "url": "https://www.sakego.com.tw/brand/12119/"
    },
    {
      "id": 830,
      "name_ja": "黒牛",
      "name_zh": "黑牛",
      "url": "https://www.sakego.com.tw/brand/830/"
    }
  ]
}
```

---

# 第二版端點（已一起完成）

## 5. 搜尋酒造　`GET /breweries/search`

回傳酒造、所在縣與旗下銘柄。

| 參數 | 必填 | 說明 |
|---|---|---|
| `q` | 是 | 酒造名 |
| `limit` | 否 | 1～30，預設 10 |

```bash
curl -H "X-API-Key: $SAKEGO_KEY" "https://www.sakego.com.tw/api/breweries/search?q=旭酒造&limit=1"
```

範例回傳：

```json
{
  "query": "旭酒造",
  "results": [
    {
      "id": 1905,
      "name_ja": "旭酒造",
      "name_zh": "旭酒造",
      "prefecture": {
        "id": 24,
        "name_ja": "三重県",
        "name_zh": "三重縣",
        "url": "https://www.sakego.com.tw/area/24/"
      },
      "brands": [
        {
          "id": 72254,
          "name_ja": "伊勢旭",
          "name_zh": "伊勢旭",
          "rank": null,
          "url": "https://www.sakego.com.tw/brand/72254/"
        }
      ],
      "url": "https://www.sakego.com.tw/brewery/1905/"
    }
  ]
}
```

## 6. 得獎紀錄　`GET /awards`

IWC 冠軍清酒、Kura Master 主席獎與評審團獎、全國新酒鑑評會金獎等。不帶 `year` 回全部；`available_years` 列出有資料的年份。對應得到銘柄時 `url` 連到銘柄頁，否則連到得獎頁。

| 參數 | 必填 | 說明 |
|---|---|---|
| `year` | 否 | `YYYY` |

```bash
curl -H "X-API-Key: $SAKEGO_KEY" "https://www.sakego.com.tw/api/awards?year=2025"
```

範例回傳：

```json
{
  "year": "2025",
  "available_years": [
    2026,
    2025,
    …
  ],
  "results": [
    {
      "year": 2025,
      "competition": "IWC",
      "award": "冠軍清酒（Champion Sake）",
      "product": "純米大吟釀",
      "category": "純米大吟釀",
      "brand": "七賢",
      "brewery": "山梨銘釀",
      "prefecture": "山梨県",
      "brand_id": 535,
      "source": "https://jp.sake-times.com/special/pr/pr_iwc4_001",
      "url": "https://www.sakego.com.tw/brand/535/"
    },
    {
      "year": 2025,
      "competition": "全國新酒鑑評會",
      "award": "金獎",
      "product": "",
      "category": "令和6釀造年度",
      "brand": "力士",
      "brewery": "釜屋",
      "prefecture": "埼玉県",
      "brand_id": null,
      "source": "https://www.pref.saitama.lg.jp/documents/271009/news2025072501.pdf",
      "url": "https://www.sakego.com.tw/awards/"
    },
    …
  ]
}
```

## 7. 地區或縣的人氣銘柄　`GET /regions/{region}/brands`

`region` 可填地區（北海道、東北、關東、北陸・甲信越、東海、近畿、中國、四國、九州・沖繩，可只填前兩字）或縣名（山形、新潟縣、新潟県皆可）。依全國排名、縣內排名排序，只列有排名的銘柄。查不到地區回空的 `results` 與 `available_regions`。

| 參數 | 必填 | 說明 |
|---|---|---|
| `region` | 是 | 地區或縣名（網址中請做 URL 編碼） |
| `limit` | 否 | 1～100，預設 20 |

```bash
curl -H "X-API-Key: $SAKEGO_KEY" "https://www.sakego.com.tw/api/regions/山形/brands?limit=3"
```

範例回傳：

```json
{
  "region": "山形縣",
  "sort": "全國排名優先，其次縣內排名",
  "results": [
    {
      "id": 144,
      "name_ja": "十四代",
      "name_zh": "十四代",
      "brewery": {
        "id": 96,
        "name_ja": "高木酒造",
        "name_zh": "高木酒造",
        "url": "https://www.sakego.com.tw/brewery/96/"
      },
      "prefecture": {
        "id": 6,
        "name_ja": "山形県",
        "name_zh": "山形縣",
        "url": "https://www.sakego.com.tw/area/6/"
      },
      "flavor_tags": [
        "果香",
        "甘味",
        "鮮味",
        "高雅",
        "華麗",
        "哈密瓜"
      ],
      "rank": 2,
      "score": 4.14,
      "maoge_score": null,
      "url": "https://www.sakego.com.tw/brand/144/",
      "area_rank": 1
    },
    {
      "id": 1217,
      "name_ja": "栄光冨士",
      "name_zh": "榮光冨士",
      "brewery": {
        "id": 857,
        "name_ja": "冨士酒造",
        "name_zh": "冨士酒造",
        "url": "https://www.sakego.com.tw/brewery/857/"
      },
      "prefecture": {
        "id": 6,
        "name_ja": "山形県",
        "name_zh": "山形縣",
        "url": "https://www.sakego.com.tw/area/6/"
      },
      "flavor_tags": [
        "氣泡感",
        "甘味",
        "果香",
        "多汁",
        "苦味",
        "鮮味"
      ],
      "rank": 21,
      "score": 4.016,
      "maoge_score": null,
      "url": "https://www.sakego.com.tw/brand/1217/",
      "area_rank": 2
    },
    {
      "id": 156,
      "name_ja": "くどき上手",
      "name_zh": "くどき上手",
      "brewery": {
        "id": 105,
        "name_ja": "亀の井酒造",
        "name_zh": "龜の井酒造",
        "url": "https://www.sakego.com.tw/brewery/105/"
      },
      "prefecture": {
        "id": 6,
        "name_ja": "山形県",
        "name_zh": "山形縣",
        "url": "https://www.sakego.com.tw/area/6/"
      },
      "flavor_tags": [
        "甘味",
        "果香",
        "多汁",
        "華麗",
        "鮮味",
        "苦味"
      ],
      "rank": 29,
      "score": 4.012,
      "maoge_score": null,
      "url": "https://www.sakego.com.tw/brand/156/",
      "area_rank": 3
    }
  ]
}
```

## 8. 附近店家　`GET /shops/nearby`

依座標找最近的台灣日本酒店家，適合 LINE 使用者傳送「位置訊息」時回覆。附近範圍內（預設 5 公里，後台可調）的贊助店家排在前面，**顯示時請依 `sponsored: true` 標示「贊助」**。座標只用來計算距離，不記錄、不快取。

| 參數 | 必填 | 說明 |
|---|---|---|
| `lat`、`lng` | 是 | 緯度、經度（十進位） |
| `limit` | 否 | 1～20，預設 3 |
| `brand` | 否 | 只列有賣這個銘柄的店（銘柄編號）。店家可以只買某一支酒的贊助版位，這時只有帶 `brand` 查那支酒才會是 `sponsored: true` |

```bash
curl -H "X-API-Key: $SAKEGO_KEY" "https://www.sakego.com.tw/api/shops/nearby?lat=24.15&lng=120.66&limit=3"
```

範例回傳：

```json
{
  "sort": "附近 5 公里內的贊助店家優先，其餘依距離",
  "results": [
    {
      "name": "日清森",
      "type": "進口商・代理商",
      "city": "臺中市",
      "address": "台中市西區模範街50號",
      "phone": "",
      "distance_km": 1.0,
      "tier": "免費",
      "sponsored": false,
      "brands": [{ "id": 3338, "name_zh": "七冠馬", "url": "https://www.sakego.com.tw/brand/3338/" }],
      "map_url": "https://www.google.com/maps/search/?api=1&query=24.1438%2C120.6672",
      "url": "https://www.sake.com.tw"
    }
  ]
}
```

只有在後台填了「座標」的店家才會出現在這支 API。

---

## 毛哥說 LINE 官方帳號

杉玉錄主機已內建 LINE webhook（`https://www.sakego.com.tw/api/line/webhook`），直接在主機內部查資料，不需要另外架伺服器或 API 金鑰。設定方式見 [docs/LINE.md](LINE.md)。以下範例給其他想自行串接的程式參考。

## LINE webhook 串接範例（Node.js）

金鑰放在伺服器的環境變數，**不要寫在前端或 LINE LIFF 網頁裡**。

```js
const res = await fetch('https://www.sakego.com.tw/api/brands/search?q=' + encodeURIComponent(text) + '&limit=3', {
  headers: { 'X-API-Key': process.env.SAKEGO_API_KEY },
});
const { results } = await res.json();
// 使用者傳位置訊息時：event.message.type === 'location'
//   fetch('https://www.sakego.com.tw/api/shops/nearby?lat=' + event.message.latitude + '&lng=' + event.message.longitude, { headers: { 'X-API-Key': process.env.SAKEGO_API_KEY } })
const reply = results.length
  ? results.map(b => `${b.name_zh}（${b.prefecture?.name_zh ?? ''}・${b.brewery?.name_zh ?? ''}）\n${b.url}`).join('\n\n')
  : '找不到這支酒，換個名字試試？';
// 回覆時請加上飲酒警語：禁止酒駕　飲酒過量，有害健康
```

## Meta Muse 連接器申請

- Connection type：Raw API
- API URL：`https://www.sakego.com.tw/api`
- OpenAPI specification URL：`https://www.sakego.com.tw/api/openapi.json`
- Authentication：API key（Header `X-API-Key`）
- Privacy policy：`https://www.sakego.com.tw/privacy/`
- Terms of service：`https://www.sakego.com.tw/terms/`
- 範例提示詞：「十四代是哪裡的酒？」「薑母鴨配什麼日本酒？」「這個月日本酒人氣排名前五名」「山形縣有哪些好喝的日本酒？」

## 金鑰管理

- `data/api-keys.json` 只存金鑰的 SHA-256 雜湊，看不出原本的金鑰。
- 停用：把該金鑰的 `enabled` 改成 `false` 後部署。
- 新增金鑰（例如給 LINE 與 Muse 各一把，方便個別停用）：請 Claude 產生，不要把金鑰貼在聊天室、Email 或 GitHub。
