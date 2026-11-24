<?php
declare(strict_types=1);
require __DIR__ . '/../../src/bootstrap.php';
require_once __DIR__ . '/../../src/isbn.php';

/**
 * GET api/isbn.php?isbn=…（需登入）
 *   成功：{ok:true, book:{isbn13,title,authors,publisher,published_date,cover_url,source}}
 *   格式錯誤：400 {ok:false, error:'ISBN 格式錯誤'}
 *   查無：{ok:false, error:'查無書目資料，請手動填寫'}
 */

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    json_response(['ok' => false, 'error' => '只接受 GET'], 405);
}
require_login();

$isbn = normalize_isbn(input('isbn'));
if ($isbn === null) {
    json_response(['ok' => false, 'error' => 'ISBN 格式錯誤'], 400);
}

// 簡易頻率限制：每個 Session 每分鐘最多 20 次（避免被拿來大量打外部 API）
$now = time();
$recent = array_values(array_filter((array)($_SESSION['isbn_lookups'] ?? []), fn($t) => is_int($t) && $t > $now - 60));
if (count($recent) >= 20) {
    json_response(['ok' => false, 'error' => '查詢太頻繁，請稍後再試'], 429);
}
$recent[] = $now;
$_SESSION['isbn_lookups'] = $recent;

$r = isbn_lookup_detail($isbn);
if ($r['book'] !== null) {
    $book = $r['book'];
    $book['isbn10'] = isbn13_to_10($isbn);
    $book['source_label'] = isbn_source_label($book['source']);
    $book['needs_review'] = isbn_title_needs_review($isbn, $book['title']); // 中文書但書名是拼音
    json_response(['ok' => true, 'book' => $book]);
}
if ($r['status'] === 'error') {
    json_response(['ok' => false, 'error' => '書目查詢服務暫時無法連線，請手動填寫', 'isbn13' => $isbn]);
}
json_response(['ok' => false, 'error' => '查無書目資料，請手動填寫', 'isbn13' => $isbn]);
