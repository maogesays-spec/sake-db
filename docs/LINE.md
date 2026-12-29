# 毛哥說 LINE 官方帳號 × 杉玉錄 自動回覆

使用者在 LINE 傳訊息給毛哥說，杉玉錄主機上的程式（`api/line.php`）查杉玉錄資料後自動回覆。
不需要另外租伺服器，跟網站放在同一台遠振主機。

```
LINE 使用者 → LINE 平台 → https://www.sakego.com.tw/api/line/webhook → 查杉玉錄資料 → LINE Reply API 回覆
```

## 會回什麼

| 使用者傳 | 回覆 |
|---|---|
| 排名、第一名、熱門、人氣 | 本月全國人氣前 5 名＋排名頁＋推薦榜專欄 |
| 菜名（薑母鴨、麻辣鍋、火鍋、燒肉、壽司、刺身、鹽酥雞…）或「配什麼」 | 建議風格、酸度、溫度、3 支範例銘柄＋銘柄頁 |
| 酒名（十四代、新政、獺祭…，中文日文都可）或「○○介紹」 | 酒造・產地、全國排名與分數、風味、台灣參考價格帶（有填才顯示）、杉玉錄收錄的台灣店家＋銘柄頁 |
| 新手、入門、第一支 | 新手選酒建議＋專欄 |
| 送禮 | 送禮建議＋專欄 |
| 哪裡買、買酒 | 台灣不能網路賣酒的提醒＋請傳位置找附近店家；「十四代哪裡買」會直接列出有賣的店家 |
| 條碼數字（例 4901234567894，可含空格或 -） | 有收錄：酒款名、特定名稱、精米步合、酒精度、簡易描述＋酒款頁、銘柄頁；還沒評過：提醒打酒名查銘柄＋掃條碼頁；數字不對：請再對一次 |
| 酒標照片（後台「拍酒標辨識」打開時；群組不回） | AI 讀到的銘柄、酒造、特定名稱＋對應的銘柄頁（最多 3 個）；不是酒標或今天名額用完會說明。詳見 [LABEL-AI.md](LABEL-AI.md) |
| 掃條碼、掃碼、條碼 | 掃條碼查酒網頁（用手機內建瀏覽器開啟，相機比較穩） |
| 傳送位置（📍） | 最近 3 家店家：名稱、距離、地址、電話、Google 地圖＋先打電話確認 |
| 自由問句（例「吃滷味要配什麼清酒」；後台「問毛哥 AI」打開時，一對一聊天才有） | AI 用毛哥口吻回答，先查杉玉錄資料，附最相關的一支銘柄頁。詳見 [ASK-AI.md](ASK-AI.md) |
| 問毛哥 | 問毛哥 AI 打開時：提示可以直接打字問問題 |
| 其他 | 使用說明＋杉玉錄首頁、專欄連結 |

- 每則回覆最後一行都是法定警語「禁止酒駕　飲酒過量，有害健康　未滿十八歲禁止飲酒」
- 不放購買連結、不說即時庫存、不承諾價格；贊助店家標示「（贊助）」
- 每則回覆下方有快速按鈕：📍找附近店家、📷掃條碼查酒（開網頁）、📸拍酒標（拍酒標辨識打開時，直接開相機）、排名、新手第一支、送禮、薑母鴨配什麼
- 圖文選單要加「掃條碼」時，動作選「連結」，網址填 `https://www.sakego.com.tw/scan/?openExternalBrowser=1`（`openExternalBrowser=1` 讓 LINE 用手機瀏覽器開，相機權限比 LINE 內建瀏覽器穩）
- 群組裡聽不懂的話不回（避免洗版）；查不到資料時回「暫時查不到，等一下再試」
- 圖文選單要加「問毛哥」時，動作選「文字」，內容填 `問毛哥`

## 第一次設定（毛哥自己操作，約 10 分鐘）

> ⚠️ Channel Secret 與 Channel Access Token 等同 LINE 帳號的鑰匙：**不要貼在聊天室、Email、文件或 GitHub 的程式碼裡**，只放在 GitHub Secrets。

1. **LINE Official Account Manager** → 設定 → Messaging API → 「啟用 Messaging API」（選既有的 Provider 或新建一個）
2. **LINE Developers**（developers.line.biz）→ 選這個 Channel → **Basic settings** 分頁 → 複製 **Channel secret**
3. 同一個 Channel → **Messaging API** 分頁 → 最下面 **Channel access token (long-lived)** → Issue → 複製
4. **GitHub** → maogesays-spec/sake-db → Settings → Secrets and variables → Actions → New repository secret，新增兩個：
   - `LINE_CHANNEL_SECRET`：貼上第 2 步的 Channel secret
   - `LINE_CHANNEL_ACCESS_TOKEN`：貼上第 3 步的 token
5. 到 GitHub → Actions → 「部署網站」→ Run workflow，重新部署一次（金鑰在部署時才寫進主機）
6. 回到 LINE Developers → Messaging API 分頁：
   - **Webhook URL** 填 `https://www.sakego.com.tw/api/line/webhook` → Update → 按 **Verify**，出現 Success 就成功
   - 打開 **Use webhook**
7. LINE Official Account Manager → 回應設定：
   - 「Webhook」開啟
   - 「自動回應訊息」關閉（不然會跟杉玉錄的回覆重複）
   - 「加入好友的歡迎訊息」可以保留

## 驗收

用手機傳這 7 則，每則都要有回覆、有可點的連結、最後一行是警語、沒有購買連結：

`排名`、`薑母鴨配什麼`、`十四代`、`新手第一支`、`哪裡買`、傳一個台中的位置、隨便一句話

## 金鑰怎麼保管

- GitHub Secrets → 部署到遠振時才寫進主機的 `api/_data/line-secrets.php`
- 這個檔案不在 repo、不在 GitHub 的建置檔裡；`api/.htaccess` 禁止從網路讀取 `_data/`
- 主機收到訊息時先用 Channel Secret 驗證 LINE 簽章（`x-line-signature`），驗證失敗回 401，假冒的請求不會被處理
- LINE webhook 直接在主機內部查資料，不經網路、不需要杉玉錄 API 金鑰，所以沒有另一把金鑰要保管
- 要換 token：在 LINE Developers 重新 Issue → 更新 GitHub Secret → 重新部署

## 隱私

- 不儲存座標；問毛哥 AI 關閉時不儲存訊息內容
- 問毛哥 AI 打開時記錄問題原文（使用者只存 LINE 帳號的雜湊），90 天後自動刪除，只有後台看得到；拍酒標辨識只記雜湊與張數，7 天後刪除
- 使用者傳的位置只用來計算距離，算完就丟，不快取
- 隱私權政策（/privacy/）已說明位置資訊只用於找附近店家

## 之後可以加（v2）

- AI 自由問答（現在是關鍵字判斷）
- Rich Menu 按鈕直接觸發「排名」「找附近店家」
- 新專欄上架時推播（Push API 要收費，需先評估則數）
