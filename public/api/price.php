<?php
declare(strict_types=1);
require __DIR__ . '/../../src/bootstrap.php';

/**
 * 價格建議 API（G3）：GET api/price.php?isbn=…&condition=…&original_price=…
 *   200 {ok:true, isbn13, condition, suggestion:{low, high, median, method, sample_size, label}}
 *   400 ISBN 格式錯誤／書況不在 CONDITION_LABELS／原價格式錯誤
 *   401 未登入（上架頁面才需要，避免被當成公開查價服務大量抓取）
 *   405 非 GET
 */
require_login();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    header('Allow: GET');
    json_response(['ok' => false, 'error' => '只接受 GET 請求'], 405);
}

$isbn = normalize_isbn(input('isbn'));
if ($isbn === null) {
    json_response(['ok' => false, 'error' => 'ISBN 格式錯誤（請輸入 10 碼或 13 碼 ISBN）'], 400);
}

$condition = input('condition');
if (!array_key_exists($condition, CONDITION_LABELS)) {
    json_response(['ok' => false, 'error' => '書況不正確'], 400);
}

$originalPrice = null;
$rawOriginal = input('original_price');
if ($rawOriginal !== '') {
    $originalPrice = parse_price($rawOriginal);
    if ($originalPrice === null) {
        json_response(['ok' => false, 'error' => '原價必須是 1–100000 的整數'], 400);
    }
}

header('Cache-Control: no-store');
json_response([
    'ok'         => true,
    'isbn13'     => $isbn,
    'condition'  => $condition,
    'suggestion' => price_suggest($isbn, $condition, $originalPrice),
]);
