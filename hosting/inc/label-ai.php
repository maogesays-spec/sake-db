<?php
// 拍酒標辨識：呼叫 Anthropic 官方 PHP SDK 讀酒標文字（PHP 8.1 以上才會載入這個檔案，見 label.php）
// 照片只放在這次請求裡，不存檔、不寫 log
declare(strict_types=1);
require_once __DIR__ . '/vendor/autoload.php';

use Anthropic\Client;
use Anthropic\Core\Exceptions\APIConnectionException;
use Anthropic\Core\Exceptions\APIStatusException;
use Anthropic\Core\Exceptions\AuthenticationException;
use Anthropic\Core\Exceptions\PermissionDeniedException;
use Anthropic\Core\Exceptions\RateLimitException;
use GuzzleHttp\Client as GuzzleClient;

const LABEL_ORDER = <<<'TXT'
讀標順序（先定酒造／銘柄，再定商品）：
1. 銘柄是主鍵：通常是漢字，多為直書或書法體，常在標籤右側或中央，字不一定最大。先找到它。
2. 大型英文字、羅馬字、藝術字多半是系列名（例如「Seven」「Silver 7」），不是銘柄，不要填進 brand；系列名寫進 name。
3. 純米大吟醸、純米吟醸、生酛純米這類特定名稱全日本都有，只填進 grade 與 name，永遠不可以當成 brand。
4. 背標（裏ラベル）印有製造者名稱、地址、アルコール分、原料米、精米歩合、容量：製造者填 brewery，規格照抄。
5. 瓶色、標籤顏色、構圖只能幫你找字，不能拿來決定銘柄。
6. 定了銘柄之後，一定要再找「系列名／酒款固有名」：常在瓶頸的小標籤（頸標）、銘柄名旁邊或下方的小字、肩標、英文或羅馬字的小字。字很小也要讀，讀到就寫進 name。只讀到銘柄、沒讀到系列名時 name 才填空字串（系統會列出這個銘柄的酒款讓使用者挑，不算辨識失敗）。
例：深藍瓶、標籤上巨大的藝術字「Seven」、右側直書小字「神泉」、小字「純米吟醸」→ brand「神泉」、name「Seven 純米吟醸」、grade「純米吟醸」。
例：正面大字書法體「十四代」、瓶頸小標籤「本丸」→ brand「十四代」、name「本丸」。
找不到銘柄時 brand 填空字串，不要用系列名或特定名稱代替。
TXT;
const LABEL_PROMPT = <<<'TXT'
這是照片（一張，或同一支酒的正面和背面），可能是日本的酒（日本酒、燒酎、泡盛、梅酒等）的酒標。請讀出酒標上的文字並填入欄位：
- kind：酒的種類
  - sake：日本酒（清酒），包括純米、吟釀、本釀造、生酒、濁酒、古酒等
  - craft_sake：Craft Sake（クラフトサケ），以米釀造、加了水果或啤酒花等材料的酒（日本法規上多為「その他の醸造酒」）
  - liqueur：梅酒、柚子酒等日本的果實酒或利口酒（リキュール）
  - shochu：本格燒酎、泡盛
  - other：威士忌、葡萄酒、啤酒等其他酒類，或不是酒標的照片、完全看不清楚
- brand：銘柄名，照酒標上的寫法（日文漢字或假名），例如「十四代」「新政」「森伊蔵」；不確定就填空字串
- brand_guess：酒標上的銘柄只有羅馬拼音、英文或假名時，填你判斷的日文漢字寫法，例如「NANAKANBA」填「七冠馬」、「DASSAI」填「獺祭」；酒標已經有漢字或不確定就填空字串（只用來查資料庫，不會當成酒標上的字）
- brewery：酒造名，例如「高木酒造」；酒標上沒有就填空字串
- prefecture：都道府縣，例如「山形県」；沒有就填空字串
- product：酒標上的完整商品名（other 時填看得出來的酒名，例如「山崎 12年」，看不出來就填空字串）
- name：商品名中「銘柄名以外」的部分，連規格字一起照抄，例如「獺祭 純米大吟醸 磨き二割三分」就填「純米大吟醸 磨き二割三分」、「十四代 本丸」填「本丸」；看不清楚的字不要猜，填空字串
- grade：特定名稱，例如「純米大吟醸」「本醸造」；沒有就填空字串
- polish：精米歩合的數字，例如「45%」填「45」；沒印就空字串
- abv：アルコール分，例如「16度」填「16」、「15度以上16度未満」填「15-16」；沒印就空字串
- ml：內容量換算成 ml，例如「720ml」填「720」、「1.8L」填「1800」；沒印就空字串
- rice：原料米／使用米的品種，例如「山田錦」；沒印就空字串
- confidence：讀得很清楚填 high，部分猜測填 medium，大多看不清填 low
只填酒標上看得到的文字，看不到的不要猜。
TXT;
const LABEL_CHECK_PROMPT = <<<'TXT'
看這張照片，判斷是不是下列日本的酒的酒標或酒瓶：日本酒（清酒）、Craft Sake（クラフトサケ）、梅酒或柚子酒等日本的果實酒・利口酒、本格燒酎、泡盛。
- in_scope：是上述任一種，或沒辦法確定（例如書法字看不懂、照片模糊）時填 true；只有很確定是其他東西（威士忌、葡萄酒、啤酒、其他國家的酒、不是酒的照片）才填 false
- what：照片裡的酒名或東西，例如「山崎 12年 威士忌」「咖啡杯」；看不出來就填空字串
TXT;
const LABEL_KINDS = ['sake', 'craft_sake', 'liqueur', 'shochu', 'other'];

function label_ai_client(string $key): Client {
  $c = app_config(); $base = (string)($c['anthropic_base_url'] ?? '');
  $base = preg_match('#^http://127\.0\.0\.1:\d{2,5}$#', $base) ? $base : null; // 只給測試用（指向本機的假伺服器）
  return new Client(apiKey: $key, baseUrl: $base, requestOptions: ['transporter' => new GuzzleClient(['timeout' => 45.0]), 'maxRetries' => 1]);
}
// 送一張照片和提示，取回結構化的 JSON；失敗時回 ['ok' => false, 'error' => 給使用者看的訊息]
function label_ai_ask(array $imgs, string $model, string $key, string $prompt, array $schema): array {
  if (isset($imgs['mime'])) $imgs = [$imgs];
  $content = [];
  foreach ($imgs as $i => $img) {
    if (count($imgs) > 1) $content[] = ['type' => 'text', 'text' => $i === 0 ? '正面酒標：' : '背面酒標：'];
    $content[] = ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => $img['mime'], 'data' => $img['data']]];
  }
  $content[] = ['type' => 'text', 'text' => $prompt];
  $client = label_ai_client($key);
  // Opus、Sonnet：被安全機制拒絕時，由 API 自動改用適合的模型重試（Haiku 沒有這個功能）
  $fallback = strpos($model, 'claude-haiku') !== 0;
  try {
    $m = $client->beta->messages->create(
      model: $model,
      maxTokens: 4000,
      messages: [['role' => 'user', 'content' => $content]],
      outputConfig: ['effort' => 'low', 'format' => ['type' => 'json_schema', 'schema' => $schema]],
      fallbacks: $fallback ? 'default' : null,
      betas: $fallback ? ['server-side-fallback-2026-07-01'] : null,
    );
  } catch (RateLimitException $e) { return ['ok' => false, 'error' => '辨識的人太多了，請過一分鐘再試。'];
  } catch (AuthenticationException | PermissionDeniedException $e) { return ['ok' => false, 'error' => '拍酒標辨識暫時無法使用，請直接打酒名查詢。'];
  } catch (APIConnectionException $e) { return ['ok' => false, 'error' => '辨識逾時，請再試一次。'];
  } catch (APIStatusException $e) { return ['ok' => false, 'error' => '辨識暫時失敗，請再試一次。'];
  } catch (Throwable $e) { return ['ok' => false, 'error' => '辨識暫時失敗，請再試一次。']; }
  if ($m->stopReason !== 'end_turn') return ['ok' => false, 'error' => '這張照片讀不出來，換個角度、靠近酒標再拍一次。'];
  $text = '';
  foreach ($m->content as $b) if (($b->type ?? '') === 'text') $text .= $b->text;
  $r = json_decode($text, true);
  return is_array($r) ? ['ok' => true, 'json' => $r] : ['ok' => false, 'error' => '這張照片讀不出來，換個角度、靠近酒標再拍一次。'];
}
function label_ai_str($v): string { return is_string($v) ? mb_substr(trim($v), 0, 100, 'UTF-8') : ''; }
// 先用便宜的 Haiku 快速判斷是不是收錄範圍內的酒；很確定不是才回 in_scope=false
function label_ai_check(array $img, string $key): array {
  $schema = ['type' => 'object', 'additionalProperties' => false, 'required' => ['in_scope', 'what'], 'properties' => ['in_scope' => ['type' => 'boolean'], 'what' => ['type' => 'string']]];
  $r = label_ai_ask($img, 'claude-haiku-5-5', $key, LABEL_CHECK_PROMPT, $schema);
  if (!$r['ok']) return $r;
  if (!is_bool($r['json']['in_scope'] ?? null)) return ['ok' => true, 'in_scope' => true, 'what' => '']; // 看不懂就交給正式辨識
  return ['ok' => true, 'in_scope' => $r['json']['in_scope'], 'what' => label_ai_str($r['json']['what'] ?? '')];
}
function label_ai_read(array $imgs, string $model, string $key): array {
  $schema = ['type' => 'object', 'additionalProperties' => false, 'required' => ['kind', 'brand', 'brand_guess', 'brewery', 'prefecture', 'product', 'name', 'grade', 'polish', 'abv', 'ml', 'rice', 'confidence'], 'properties' => [
    'kind' => ['type' => 'string', 'enum' => LABEL_KINDS], 'brand' => ['type' => 'string'], 'brand_guess' => ['type' => 'string'], 'brewery' => ['type' => 'string'], 'prefecture' => ['type' => 'string'],
    'product' => ['type' => 'string'], 'name' => ['type' => 'string'], 'grade' => ['type' => 'string'], 'polish' => ['type' => 'string'], 'abv' => ['type' => 'string'], 'ml' => ['type' => 'string'], 'rice' => ['type' => 'string'], 'confidence' => ['type' => 'string', 'enum' => ['high', 'medium', 'low']],
  ]];
  $a = label_ai_ask($imgs, $model, $key, LABEL_ORDER . "\n\n" . LABEL_PROMPT, $schema);
  if (!$a['ok']) return $a;
  $r = $a['json'];
  if (!in_array($r['kind'] ?? null, LABEL_KINDS, true)) return ['ok' => false, 'error' => '這張照片讀不出來，換個角度、靠近酒標再拍一次。'];
  $s = 'label_ai_str';
  return ['ok' => true, 'read' => ['kind' => $r['kind'], 'is_sake' => $r['kind'] !== 'other', 'brand' => $s($r['brand'] ?? ''), 'brandGuess' => $s($r['brand_guess'] ?? ''), 'brewery' => $s($r['brewery'] ?? ''), 'prefecture' => $s($r['prefecture'] ?? ''),
    'product' => $s($r['product'] ?? ''), 'name' => $s($r['name'] ?? ''), 'grade' => $s($r['grade'] ?? '')] + label_specs($r) + ['confidence' => in_array($r['confidence'] ?? '', ['high', 'medium', 'low'], true) ? $r['confidence'] : 'low']];
}
