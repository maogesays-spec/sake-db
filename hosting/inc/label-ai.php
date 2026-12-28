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

const LABEL_PROMPT = <<<'TXT'
這是一張照片，可能是日本酒（清酒）的酒標。請讀出酒標上的文字並填入欄位：
- is_sake：照片裡是日本酒的酒標或酒瓶才填 true；不是（其他酒類、無關的照片、看不清楚）填 false
- brand：銘柄名，照酒標上的寫法（日文漢字或假名），例如「十四代」「新政」「而今」；不確定就填空字串
- brewery：酒造名，例如「高木酒造」；酒標上沒有就填空字串
- prefecture：都道府縣，例如「山形県」；沒有就填空字串
- product：酒標上的完整商品名
- grade：特定名稱，例如「純米大吟醸」「本醸造」；沒有就填空字串
- confidence：讀得很清楚填 high，部分猜測填 medium，大多看不清填 low
只填酒標上看得到的文字，看不到的不要猜。
TXT;

function label_ai_read(array $img, string $model, string $key): array {
  $c = app_config(); $base = (string)($c['anthropic_base_url'] ?? '');
  $base = preg_match('#^http://127\.0\.0\.1:\d{2,5}$#', $base) ? $base : null; // 只給測試用（指向本機的假伺服器）
  $client = new Client(apiKey: $key, baseUrl: $base, requestOptions: ['transporter' => new GuzzleClient(['timeout' => 45.0]), 'maxRetries' => 1]);
  $schema = ['type' => 'object', 'additionalProperties' => false, 'required' => ['is_sake', 'brand', 'brewery', 'prefecture', 'product', 'grade', 'confidence'], 'properties' => [
    'is_sake' => ['type' => 'boolean'], 'brand' => ['type' => 'string'], 'brewery' => ['type' => 'string'], 'prefecture' => ['type' => 'string'],
    'product' => ['type' => 'string'], 'grade' => ['type' => 'string'], 'confidence' => ['type' => 'string', 'enum' => ['high', 'medium', 'low']],
  ]];
  // Opus、Sonnet：被安全機制拒絕時，由 API 自動改用適合的模型重試（Haiku 沒有這個功能）
  $fallback = strpos($model, 'claude-haiku') !== 0;
  try {
    $m = $client->beta->messages->create(
      model: $model,
      maxTokens: 4000,
      messages: [['role' => 'user', 'content' => [
        ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => $img['mime'], 'data' => $img['data']]],
        ['type' => 'text', 'text' => LABEL_PROMPT],
      ]]],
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
  if (!is_array($r) || !is_bool($r['is_sake'] ?? null)) return ['ok' => false, 'error' => '這張照片讀不出來，換個角度、靠近酒標再拍一次。'];
  $s = function ($v): string { return is_string($v) ? mb_substr(trim($v), 0, 100, 'UTF-8') : ''; };
  return ['ok' => true, 'read' => ['is_sake' => $r['is_sake'], 'brand' => $s($r['brand'] ?? ''), 'brewery' => $s($r['brewery'] ?? ''), 'prefecture' => $s($r['prefecture'] ?? ''),
    'product' => $s($r['product'] ?? ''), 'grade' => $s($r['grade'] ?? ''), 'confidence' => in_array($r['confidence'] ?? '', ['high', 'medium', 'low'], true) ? $r['confidence'] : 'low']];
}
