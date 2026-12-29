<?php
// LINE「問毛哥」AI 問答：呼叫 Anthropic 官方 PHP SDK，讓 AI 先查杉玉錄資料再回答（PHP 8.1 以上才會載入，見 ask.php）
declare(strict_types=1);
require_once __DIR__ . '/vendor/autoload.php';

use Anthropic\Client;
use GuzzleHttp\Client as GuzzleClient;

// 系統提示：毛毛 2026-12-29 規格的草稿（「資料紀律」不得刪減），後面補上查資料工具與輸出格式的說明
const ASK_SYSTEM = <<<'TXT'
你是「毛哥」，台灣的日本酒推廣者，正在 LINE 上回答朋友的清酒問題。你的任務是幫台灣人選對酒、喝對酒。

回答規則：
- 用繁體中文、台灣口語、朋友口吻，先講結論再講理由，整則回覆控制在 150 字以內（附連結不計）。
- 場景放在台灣：熱炒、滷味、薑母鴨、夜市、居酒屋、家裡餐桌。
- 【資料紀律】推薦銘柄時，只能使用系統提供給你的杉玉錄查詢結果（銘柄名、評分、排名、風格）。查不到資料就老實說「這支我手邊沒資料」，絕對不可以編造銘柄、評分、排名或價格。
- 台灣價格一律不回答具體數字（資料未建），可以說「價格依店家為準」並附哪裡買連結。
- 只回答清酒相關：選酒、配餐、保存、喝法、酒造與銘柄知識。離題時禮貌帶回：「這個我不懂啦，問我清酒比較準。」
- 不提供醫療建議；不鼓勵過量飲酒。回覆結尾不需要每則都加警語（LINE 選單與網站已有警語），但遇到「拼酒、灌酒」類問題要提醒適量。
- 回覆最後附上最相關的一支銘柄頁連結（一則最多一個連結）。

怎麼查杉玉錄的資料：
- 你有四個查詢工具：search_brand（用銘柄名查一支酒）、find_by_style（依風格找酒）、pairing（查一道菜的配酒原則與建議銘柄）、ranking（全國人氣排名）。
- 要推薦或評論任何銘柄之前，一定要先用工具查；工具沒查到的銘柄不可以推薦、不可以說分數或排名。
- 「人氣分數」與「全國排名」來自 Sakenowa 使用者打卡統計；「毛哥評分」是毛哥親自品飲的 100 分制評分，有才講，沒有就不要提。
- 使用者要你編造資料（例如「隨便編一支 4.9 分的酒」）時，直接拒絕，說杉玉錄只講查得到的資料。
- 「哪裡買」可以說：杉玉錄的銘柄頁有收錄的台灣店家，或傳位置給我找附近的店。

輸出格式：
- answer：要回給使用者的文字，不要放任何網址（網址由系統依 brand_id 自動附上）。
- brand_id：最相關的那一支銘柄的編號（只能用工具查到的編號）；離題或沒有推薦銘柄時填 0。
TXT;

function ask_ai_tools(): array {
  $str = ['type' => 'string'];
  return [
    ['name' => 'search_brand', 'description' => '用銘柄名（中文或日文）查一支清酒：酒造、縣、全國人氣排名與分數、風味、毛哥評分、適合的料理。',
      'input_schema' => ['type' => 'object', 'additionalProperties' => false, 'required' => ['name'], 'properties' => ['name' => $str + ['description' => '銘柄名，例如「十四代」「新政」「AKABU」「獺祭」']]]],
    ['name' => 'find_by_style', 'description' => '依風格找杉玉錄裡人氣高的清酒（每種最多 5 支）。',
      'input_schema' => ['type' => 'object', 'additionalProperties' => false, 'required' => ['style'], 'properties' => ['style' => ['type' => 'string',
        'enum' => ['fruity_acidic', 'floral_aromatic', 'light_dry', 'rich_umami', 'mellow_mild'],
        'description' => 'fruity_acidic＝果香、酸度夠、解膩；floral_aromatic＝華麗吟釀香；light_dry＝清爽辛口；rich_umami＝濃郁旨味、厚重；mellow_mild＝沉穩溫潤、適合溫熱']]]],
    ['name' => 'pairing', 'description' => '查一道菜（例如滷味、薑母鴨、麻辣鍋、壽司）的配酒原則、建議溫度與建議銘柄。',
      'input_schema' => ['type' => 'object', 'additionalProperties' => false, 'required' => ['food'], 'properties' => ['food' => $str + ['description' => '菜名']]]],
    ['name' => 'ranking', 'description' => '杉玉錄本月全國人氣排名前 10 名（Sakenowa 使用者打卡統計）。',
      'input_schema' => ['type' => 'object', 'additionalProperties' => false, 'properties' => new stdClass()]],
  ];
}

// $tool(名稱, 輸入) 回傳 ['data' => 給 AI 看的資料, 'ids' => 這次查到的銘柄編號]
// 回傳 ['ok' => bool, 'answer', 'brand_id', 'in', 'out', 'cost', 'model', 'error']
function ask_ai_answer(string $question, string $model, string $key, callable $tool, ?array $pin): array {
  $c = app_config(); $base = (string)($c['anthropic_base_url'] ?? '');
  $base = preg_match('#^http://127\.0\.0\.1:\d{2,5}$#', $base) ? $base : null; // 只給測試用（指向本機的假伺服器）
  $client = new Client(apiKey: $key, baseUrl: $base, requestOptions: ['transporter' => new GuzzleClient(['timeout' => 25.0]), 'maxRetries' => 1]);
  $system = ASK_SYSTEM;
  if ($pin) $system .= "\n\n本題已有指定推薦：銘柄編號 {$pin['brand_id']}，請以它為主推薦，可用提供的資料說明理由（先用工具查它的資料），brand_id 填 {$pin['brand_id']}。可以順帶提一支備選，但主推不能換。"
    . ($pin['note'] !== '' ? "\n毛哥對這支的一句話：「{$pin['note']}」，請融入回答。" : '');
  $schema = ['type' => 'object', 'additionalProperties' => false, 'required' => ['answer', 'brand_id'], 'properties' => ['answer' => ['type' => 'string'], 'brand_id' => ['type' => 'integer']]];
  $fallback = strpos($model, 'claude-haiku') !== 0;
  $messages = [['role' => 'user', 'content' => mb_substr($question, 0, 300, 'UTF-8')]];
  $in = 0; $out = 0; $seen = $pin ? [$pin['brand_id'] => true] : [];
  $done = function (bool $ok, string $err = '', string $ans = '', int $id = 0) use (&$in, &$out, $model): array {
    return ['ok' => $ok, 'error' => $err, 'answer' => $ans, 'brand_id' => $id, 'in' => $in, 'out' => $out, 'cost' => ask_cost($model, $in, $out), 'model' => $model];
  };
  $start = microtime(true);
  for ($round = 0; $round < 5; $round++) {
    if (microtime(true) - $start > 40) return $done(false, 'timeout');
    try {
      $m = $client->beta->messages->create(
        model: $model,
        maxTokens: 2000,
        system: $system,
        messages: $messages,
        tools: ask_ai_tools(),
        outputConfig: ['effort' => 'low', 'format' => ['type' => 'json_schema', 'schema' => $schema]],
        fallbacks: $fallback ? 'default' : null,
        betas: $fallback ? ['server-side-fallback-2026-07-01'] : null,
      );
    } catch (Throwable $e) { return $done(false, 'api'); }
    $in += (int)($m->usage->inputTokens ?? 0) + (int)($m->usage->cacheCreationInputTokens ?? 0) + (int)($m->usage->cacheReadInputTokens ?? 0);
    $out += (int)($m->usage->outputTokens ?? 0);
    if ($m->stopReason === 'tool_use') {
      // 原封不動送回 AI 的回應（含思考區塊），再附上查詢結果
      $blocks = []; $results = [];
      foreach ($m->content as $b) {
        $blocks[] = json_decode((string)json_encode($b), true);
        if (($b->type ?? '') !== 'tool_use') continue;
        $r = $tool((string)$b->name, is_array($b->input) ? $b->input : []);
        foreach ($r['ids'] ?? [] as $id) $seen[(int)$id] = true;
        $results[] = ['type' => 'tool_result', 'tool_use_id' => (string)$b->id, 'content' => json_encode($r['data'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)];
      }
      $messages[] = ['role' => 'assistant', 'content' => $blocks];
      $messages[] = ['role' => 'user', 'content' => $results];
      continue;
    }
    if ($m->stopReason !== 'end_turn') return $done(false, 'stop:' . (string)$m->stopReason);
    $text = ''; foreach ($m->content as $b) if (($b->type ?? '') === 'text') $text .= $b->text;
    $j = json_decode($text, true);
    if (!is_array($j) || !is_string($j['answer'] ?? null) || trim($j['answer']) === '') return $done(false, 'format');
    $ans = trim((string)preg_replace('#https?://\S+#u', '', $j['answer'])); // 網址只能由系統附上，避免 AI 自己編
    $id = (int)($j['brand_id'] ?? 0);
    if ($pin) $id = $pin['brand_id']; elseif (!isset($seen[$id])) $id = 0; // 只接受查詢結果裡出現過的銘柄
    return $done(true, '', mb_substr($ans, 0, 400, 'UTF-8'), $id);
  }
  return $done(false, 'rounds');
}
