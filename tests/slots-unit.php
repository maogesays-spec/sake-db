<?php
// 哪裡買排序：由 slots.mjs 執行，用真的資料庫和 API 查詢程式。輸出 JSON 給 slots.mjs 檢查
declare(strict_types=1);
$R = dirname(__DIR__);
require $R . '/hosting/inc/source.php';
require $R . '/hosting/inc/export.php';
require $R . '/api-src/lib.php';
$b = ['ja' => 'c', 'zh' => '測試銘柄', 'brewery' => 1, 'rank' => null, 'score' => null, 'area_rank' => null, 'tags' => [], 'chart' => null, 'desc' => '', 'twPrice' => '', 'twAvail' => '', 'guides' => [], 'foods' => [], 'awards' => [], 'sakes' => [], 'shops' => []];
$base = ['v' => 'x', 'site' => 'https://www.sakego.com.tw/', 'fold' => [], 'areas' => [1 => ['ja' => 'a', 'zh' => 'a']], 'breweries' => [1 => ['ja' => 'b', 'zh' => 'b', 'area' => 1]], 'brands' => [101 => $b, 102 => $b], 'boostKm' => 5, 'shopsGeo' => []];
$db = app_db(); $shops = shops_from_db($db);
$ask = function (string $path, array $get = []): array { $_GET = $get; try { api_route(explode('/', $path)); } catch (ApiResult $r) { return $r->body['results']; } return []; };
$slim = function (array $l): array { return array_map(function ($s) { return $s['name'] . ($s['sponsored'] ? '*' : ''); }, $l); };
$near = ['lat' => '25.0330', 'lng' => '121.5650', 'limit' => '20'];
$D = with_shops($base, $shops); $v = $D['v'];
$one = $ask('brands/101');
$out = ['v' => $v, 'b101' => $slim($D['brands'][101]['shops']), 'b102' => $slim($D['brands'][102]['shops']), 'api101' => $slim($one[0]['where_to_buy_tw']), 'keys' => array_keys($one[0]['where_to_buy_tw'][0]),
  'near' => $slim($ask('shops/nearby', $near)), 'near101' => $slim($ask('shops/nearby', $near + ['brand' => '101'])), 'near102' => $slim($ask('shops/nearby', $near + ['brand' => '102'])), 'nearKeys' => array_keys($ask('shops/nearby', $near)[0])];
// 資料庫故障時用的最後清單（JSON 存取一次），以及沒有版位資料的舊清單
$D = with_shops($base, json_decode((string)json_encode($shops, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION), true)); $out['last101'] = $slim($D['brands'][101]['shops']); $out['lastNear101'] = $slim($ask('shops/nearby', $near + ['brand' => '101']));
$D = with_shops($base, array_map(function ($s) { unset($s['slots']); return $s; }, $shops)); $out['old101'] = $slim($D['brands'][101]['shops']); $out['oldNear101'] = $slim($ask('shops/nearby', $near + ['brand' => '101']));
$out['backup'] = backup_sql($db); $out['drill'] = restore_drill($db)[0];
echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
