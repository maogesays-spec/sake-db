<?php
// 後台「拍照建檔」：讀正面＋背面酒標，填酒款表單（PHP 8.1 以上才會載入，見 manage/sake-read.php）
// 照片只放在這次請求裡，不存檔、不寫 log
declare(strict_types=1);
require_once __DIR__ . '/label-ai.php';

const SAKE_READ_PROMPT = <<<'TXT'
這是同一支日本的酒的酒標照片（可能有正面和背面）。請只讀酒標上「印出來的文字」填入欄位，看不到的一律填空字串，不要猜、不要用你知道的資料補：
- kind：sake（日本酒）、craft_sake（Craft Sake）、liqueur（梅酒等利口酒）、shochu（燒酎、泡盛）、other（其他）
- brand：銘柄名，照酒標寫法，例如「獺祭」「十四代」
- brand_guess：銘柄只有羅馬拼音、英文或假名時，填你判斷的日文漢字寫法（例「NANAKANBA」填「七冠馬」）；已經有漢字或不確定就空字串
- brewery：製造者（酒造）名，例如「旭酒造株式会社」
- prefecture：製造者所在的都道府縣，例如「山口県」
- name：商品名中「銘柄名以外」的部分，例如酒標是「獺祭 純米大吟醸 磨き三割九分」就填「純米大吟醸 磨き三割九分」
- grade：特定名稱，例如「純米大吟醸」「本醸造」，沒寫就空字串
- polish：精米歩合的數字，例如「45%」填「45」
- abv：アルコール分，例如「16度」填「16」、「15度以上16度未満」填「15-16」
- ml：內容量換算成 ml，例如「720ml」填「720」、「1.8L」填「1800」
- rice：原料米／使用米的品種，例如「山田錦」，只寫「国産米」就填「国産米」
- smv：日本酒度，例如「+3」
- acidity：酸度，例如「1.4」
- jan：條碼下方印的 8 或 13 位數字，只填數字；看不清楚或沒有條碼就空字串（店家自己貼的價格條碼不要填）
- confidence：大致都讀得清楚 high，部分猜測 medium，大多看不清 low
TXT;
const SAKE_SUMMARY_PROMPT = <<<'TXT'
你在幫日本酒資料庫「杉玉錄」寫酒款的「簡易描述」。用毛哥（台灣日本酒短影音頻道「毛哥說」）親切口語的口吻，寫一到兩句、40 字以內的繁體中文。
規則：
- 只能根據下面給的資料：酒款規格、銘柄整體的風味圖與風味標籤。銘柄風味是這個銘柄所有酒款的整體傾向，不要寫成「這支喝起來」的品飲心得
- 不可以編造得獎、價格、稀有度、香氣細節或任何資料裡沒有的事
- 不要用「我喝過」「實際品飲」這類說法
- 資料太少（例如沒有風味資料、規格也只有一兩項）寫不出有內容的描述時，summary 填空字串
例：「果香華麗、口感清爽甘甜，新手也容易喜歡的一支。」
TXT;

// 送多張照片，取回酒標文字
function sake_read_ai(array $imgs, string $model, string $key): array {
  $props = []; foreach (['kind', 'brand', 'brand_guess', 'brewery', 'prefecture', 'name', 'grade', 'polish', 'abv', 'ml', 'rice', 'smv', 'acidity', 'jan', 'confidence'] as $k) $props[$k] = ['type' => 'string'];
  $props['kind'] = ['type' => 'string', 'enum' => LABEL_KINDS]; $props['confidence'] = ['type' => 'string', 'enum' => ['high', 'medium', 'low']];
  $schema = ['type' => 'object', 'additionalProperties' => false, 'required' => array_keys($props), 'properties' => $props];
  $content = [];
  foreach ($imgs as $i => $img) {
    $content[] = ['type' => 'text', 'text' => $i === 0 ? '正面酒標：' : '背面酒標：'];
    $content[] = ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => $img['mime'], 'data' => $img['data']]];
  }
  $content[] = ['type' => 'text', 'text' => LABEL_ORDER . "\n\n" . SAKE_READ_PROMPT];
  return sake_ai_call($model, $key, $content, $schema, 2000);
}
// 用規格＋銘柄風味寫簡易描述（產生一次就存進資料庫）
function sake_summary_ai(array $facts, string $model, string $key): string {
  $schema = ['type' => 'object', 'additionalProperties' => false, 'required' => ['summary'], 'properties' => ['summary' => ['type' => 'string']]];
  $r = sake_ai_call($model, $key, [['type' => 'text', 'text' => SAKE_SUMMARY_PROMPT . "\n\n資料：\n" . json_encode($facts, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)]], $schema, 1000);
  if (!$r['ok']) return '';
  $s = is_string($r['json']['summary'] ?? null) ? trim($r['json']['summary']) : '';
  $s = (string)preg_replace('#https?://\S+#u', '', $s);
  return mb_substr($s, 0, 120, 'UTF-8');
}
function sake_ai_call(string $model, string $key, array $content, array $schema, int $max): array {
  $client = label_ai_client($key); $fallback = strpos($model, 'claude-haiku') !== 0;
  try {
    $m = $client->beta->messages->create(
      model: $model,
      maxTokens: $max,
      messages: [['role' => 'user', 'content' => $content]],
      outputConfig: ['effort' => 'low', 'format' => ['type' => 'json_schema', 'schema' => $schema]],
      fallbacks: $fallback ? 'default' : null,
      betas: $fallback ? ['server-side-fallback-2026-07-01'] : null,
    );
  } catch (Throwable $e) { return ['ok' => false, 'error' => 'AI 暫時沒有回應，請再試一次。']; }
  if ($m->stopReason !== 'end_turn') return ['ok' => false, 'error' => '這組照片讀不出來，換個角度、靠近酒標再拍一次。'];
  $text = ''; foreach ($m->content as $b) if (($b->type ?? '') === 'text') $text .= $b->text;
  $r = json_decode($text, true);
  return is_array($r) ? ['ok' => true, 'json' => $r] : ['ok' => false, 'error' => '這組照片讀不出來，換個角度、靠近酒標再拍一次。'];
}
