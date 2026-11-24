<?php
declare(strict_types=1);

/**
 * ISBN 書目帶入（G2；A8 風險：多來源查詢 Google Books → Open Library）。
 *
 * isbn_lookup(string $isbn13): ?array
 *   回傳 ['isbn13','title','authors','publisher','published_date','cover_url','source']，查無或服務中斷回傳 null。
 *
 * 快取規則（isbn_cache）：
 *   found=1                 → 直接回傳快取內容
 *   found=0 且 7 天內查過    → 視為查無，回傳 null（不再打外部 API）
 *   網路失敗／API 錯誤（含 429 額度用完）→ 回傳 null，但「不寫入查無快取」（API 中斷 ≠ 查無）
 *   只有在所有來源都正常回應且都查無時，才寫入 found=0
 *
 * 只使用免費、免金鑰的端點（直接支出 0 元）。
 */

const ISBN_NOT_FOUND_TTL_DAYS = 7;
const ISBN_HTTP_TIMEOUT = 5;
const ISBN_USER_AGENT = 'TextbookExchange/1.0 (+student course project)';

const ISBN_SOURCE_LABELS = [
    'google'      => 'Google Books',
    'openlibrary' => 'Open Library',
    'manual'      => '賣家手動填寫',
    'demo'        => '示範資料（假資料）',
];

/** 查詢書目；查無或服務中斷回傳 null */
function isbn_lookup(string $isbn13): ?array
{
    return isbn_lookup_detail($isbn13)['book'];
}

/**
 * 查詢書目（含診斷資訊，給 api/isbn.php 與批次測試工具用）。
 * @return array{book: ?array, status: 'found'|'notfound'|'error'|'invalid', from_cache: bool, errors: string[]}
 */
function isbn_lookup_detail(string $isbn13, bool $useCache = true, bool $writeCache = true): array
{
    $isbn13 = normalize_isbn($isbn13) ?? '';
    if ($isbn13 === '') {
        return ['book' => null, 'status' => 'invalid', 'from_cache' => false, 'errors' => []];
    }

    if ($useCache) {
        $row = isbn_cache_get($isbn13);
        if ($row !== null) {
            if ((int)$row['found'] === 1) {
                return ['book' => isbn_row_to_book($row), 'status' => 'found', 'from_cache' => true, 'errors' => []];
            }
            if ($row['fresh_negative']) {
                return ['book' => null, 'status' => 'notfound', 'from_cache' => true, 'errors' => []];
            }
        }
    }

    $errors = [];
    $allAnswered = true;
    foreach (['google' => 'isbn_fetch_google', 'openlibrary' => 'isbn_fetch_openlibrary'] as $source => $fn) {
        $r = $fn($isbn13);
        if ($r['status'] === 'found') {
            $book = $r['book'];
            if ($writeCache) {
                isbn_cache_put($isbn13, $book);
            }
            return ['book' => $book, 'status' => 'found', 'from_cache' => false, 'errors' => $errors];
        }
        if ($r['status'] === 'error') {
            $allAnswered = false;
            $errors[] = ISBN_SOURCE_LABELS[$source] . '：' . $r['error'];
        }
    }

    if ($allAnswered) {
        if ($writeCache) {
            isbn_cache_put($isbn13, null);
        }
        return ['book' => null, 'status' => 'notfound', 'from_cache' => false, 'errors' => []];
    }
    app_log('warning', 'ISBN 書目服務查詢失敗', ['isbn' => $isbn13, 'errors' => $errors]);
    return ['book' => null, 'status' => 'error', 'from_cache' => false, 'errors' => $errors];
}

/** 讀快取；多一個 fresh_negative 欄位表示「查無」紀錄仍在 7 天有效期內 */
function isbn_cache_get(string $isbn13): ?array
{
    return db_one(
        'SELECT *, (found = 0 AND fetched_at > DATE_SUB(NOW(), INTERVAL ? DAY)) AS fresh_negative FROM isbn_cache WHERE isbn13 = ?',
        [ISBN_NOT_FOUND_TTL_DAYS, $isbn13]
    );
}

/** 只取「查到的」快取書目（上架時伺服器端決定封面與來源用） */
function isbn_cached_book(string $isbn13): ?array
{
    $row = db_one('SELECT * FROM isbn_cache WHERE isbn13 = ? AND found = 1', [$isbn13]);
    return $row ? isbn_row_to_book($row) : null;
}

/** 寫入快取；$book = null 代表查無 */
function isbn_cache_put(string $isbn13, ?array $book): void
{
    if ($book === null) {
        db_exec(
            "INSERT INTO isbn_cache (isbn13, found, source, fetched_at) VALUES (?, 0, 'none', NOW())
             ON DUPLICATE KEY UPDATE found = 0, title = '', authors = '', publisher = '', published_date = '', cover_url = NULL, source = 'none', fetched_at = NOW()",
            [$isbn13]
        );
        return;
    }
    db_exec(
        'INSERT INTO isbn_cache (isbn13, found, title, authors, publisher, published_date, cover_url, source, fetched_at)
         VALUES (?, 1, ?, ?, ?, ?, ?, ?, NOW())
         ON DUPLICATE KEY UPDATE found = 1, title = ?, authors = ?, publisher = ?, published_date = ?, cover_url = ?, source = ?, fetched_at = NOW()',
        [
            $isbn13, $book['title'], $book['authors'], $book['publisher'], $book['published_date'], $book['cover_url'], $book['source'],
            $book['title'], $book['authors'], $book['publisher'], $book['published_date'], $book['cover_url'], $book['source'],
        ]
    );
}

function isbn_row_to_book(array $row): array
{
    return [
        'isbn13'         => (string)$row['isbn13'],
        'title'          => (string)$row['title'],
        'authors'        => (string)$row['authors'],
        'publisher'      => (string)$row['publisher'],
        'published_date' => (string)$row['published_date'],
        'cover_url'      => isbn_https($row['cover_url'] ?? null),
        'source'         => (string)$row['source'],
    ];
}

/** 依欄位長度截斷並整理成統一格式；書名為空視為查無 */
function isbn_make_book(string $isbn13, string $source, string $title, array $authors, string $publisher, string $date, ?string $cover): ?array
{
    $clean = fn(string $s): string => trim((string)preg_replace('/\s+/u', ' ', $s));
    $title = $clean($title);
    if ($title === '') {
        return null;
    }
    $authors = array_values(array_filter(array_map(fn($a) => $clean((string)$a), $authors), fn($a) => $a !== ''));
    $cover = isbn_https($cover);
    return [
        'isbn13'         => $isbn13,
        'title'          => mb_substr($title, 0, 255),
        'authors'        => mb_substr(implode('、', $authors), 0, 255),
        'publisher'      => mb_substr($clean($publisher), 0, 255),
        'published_date' => mb_substr($clean($date), 0, 20),
        'cover_url'      => ($cover !== null && strlen($cover) <= 500) ? $cover : null,
        'source'         => $source,
    ];
}

/** 封面網址一律轉成 https；不是 http(s) 網址回傳 null */
function isbn_https(?string $url): ?string
{
    $url = trim((string)$url);
    if ($url === '') {
        return null;
    }
    if (str_starts_with($url, '//')) {
        $url = 'https:' . $url;
    }
    $url = (string)preg_replace('~^http://~i', 'https://', $url);
    return preg_match('~^https://[^\s"\'<>]+$~i', $url) ? $url : null;
}

/**
 * 外部書目 API 網址。預設為 Google Books／Open Library 的免金鑰端點；
 * ISBN_GOOGLE_URL／ISBN_OPENLIBRARY_URL 環境變數只供測試模擬「API 中斷」用（{isbn} 會被替換）。
 */
function isbn_api_url(string $source, string $isbn13): string
{
    $defaults = [
        'google'      => 'https://www.googleapis.com/books/v1/volumes?q=isbn:{isbn}',
        'openlibrary' => 'https://openlibrary.org/api/books?bibkeys=ISBN:{isbn}&format=json&jscmd=data',
    ];
    $override = env($source === 'google' ? 'ISBN_GOOGLE_URL' : 'ISBN_OPENLIBRARY_URL', '') ?? '';
    $url = str_replace('{isbn}', rawurlencode($isbn13), $override !== '' ? $override : $defaults[$source]);
    // 選用：Google Books API 金鑰（Google Cloud 免費申請、不產生費用）。免金鑰端點的額度全球共用，常回 429。
    $key = env('GOOGLE_BOOKS_API_KEY', '') ?? '';
    if ($source === 'google' && $override === '' && $key !== '') {
        $url .= '&key=' . rawurlencode($key);
    }
    return $url;
}

/**
 * HTTP GET 並解析 JSON。
 * @return array{ok: bool, code: int, json: ?array, error: string}
 */
function isbn_http_get_json(string $url): array
{
    if (!function_exists('curl_init')) {
        return ['ok' => false, 'code' => 0, 'json' => null, 'error' => '伺服器未啟用 curl'];
    }
    $ch = curl_init($url);
    $opts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS      => 3,
        CURLOPT_CONNECTTIMEOUT => ISBN_HTTP_TIMEOUT,
        CURLOPT_TIMEOUT        => ISBN_HTTP_TIMEOUT,
        CURLOPT_USERAGENT      => ISBN_USER_AGENT,
        CURLOPT_HTTPHEADER     => ['Accept: application/json'],
        CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS | CURLPROTO_HTTP,
    ];
    if (defined('CURLSSLOPT_NATIVE_CA')) {
        $opts[CURLOPT_SSL_OPTIONS] = CURLSSLOPT_NATIVE_CA; // Windows：使用系統憑證庫
    }
    curl_setopt_array($ch, $opts);
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    if ($body === false) {
        return ['ok' => false, 'code' => 0, 'json' => null, 'error' => '連線失敗（' . curl_error($ch) . '）'];
    }
    if ($code !== 200) {
        return ['ok' => false, 'code' => $code, 'json' => null, 'error' => $code === 429 ? 'HTTP 429（查詢額度已用完）' : "HTTP {$code}"];
    }
    $json = json_decode((string)$body, true);
    if (!is_array($json)) {
        return ['ok' => false, 'code' => $code, 'json' => null, 'error' => '回應不是 JSON'];
    }
    return ['ok' => true, 'code' => $code, 'json' => $json, 'error' => ''];
}

/**
 * Google Books：https://www.googleapis.com/books/v1/volumes?q=isbn:{isbn}
 * @return array{status: 'found'|'notfound'|'error', book?: array, error?: string}
 */
function isbn_fetch_google(string $isbn13): array
{
    $r = isbn_http_get_json(isbn_api_url('google', $isbn13));
    if (!$r['ok']) {
        return ['status' => 'error', 'error' => $r['error']];
    }
    $items = $r['json']['items'] ?? [];
    if (!is_array($items) || !$items) {
        return ['status' => 'notfound'];
    }
    // 優先選 industryIdentifiers 與查詢 ISBN 相符的那一筆（避免帶入別本書的封面／版次）
    $isbn10 = isbn13_to_10($isbn13);
    $chosen = null;
    foreach ($items as $item) {
        foreach ($item['volumeInfo']['industryIdentifiers'] ?? [] as $id) {
            $v = strtoupper((string)($id['identifier'] ?? ''));
            if ($v === $isbn13 || ($isbn10 !== null && $v === $isbn10)) {
                $chosen = $item;
                break 2;
            }
        }
    }
    $info = ($chosen ?? $items[0])['volumeInfo'] ?? [];
    $links = is_array($info['imageLinks'] ?? null) ? $info['imageLinks'] : [];
    $cover = $links['thumbnail'] ?? $links['smallThumbnail'] ?? null;
    if (is_string($cover)) {
        $cover = str_replace('&edge=curl', '', $cover);
    }
    $title = (string)($info['title'] ?? '');
    if (!empty($info['subtitle']) && is_string($info['subtitle'])) {
        $title .= '：' . $info['subtitle'];
    }
    $book = isbn_make_book(
        $isbn13,
        'google',
        $title,
        is_array($info['authors'] ?? null) ? $info['authors'] : [],
        is_string($info['publisher'] ?? null) ? $info['publisher'] : '',
        is_string($info['publishedDate'] ?? null) ? $info['publishedDate'] : '',
        is_string($cover) ? $cover : null
    );
    return $book ? ['status' => 'found', 'book' => $book] : ['status' => 'notfound'];
}

/**
 * Open Library：https://openlibrary.org/api/books?bibkeys=ISBN:{isbn}&format=json&jscmd=data
 * @return array{status: 'found'|'notfound'|'error', book?: array, error?: string}
 */
function isbn_fetch_openlibrary(string $isbn13): array
{
    $r = isbn_http_get_json(isbn_api_url('openlibrary', $isbn13));
    if (!$r['ok']) {
        return ['status' => 'error', 'error' => $r['error']];
    }
    $data = $r['json']['ISBN:' . $isbn13] ?? null;
    if (!is_array($data)) {
        return ['status' => 'notfound'];
    }
    $title = (string)($data['title'] ?? '');
    if (!empty($data['subtitle']) && is_string($data['subtitle'])) {
        $title .= '：' . $data['subtitle'];
    }
    $authors = array_map(fn($a) => is_array($a) ? (string)($a['name'] ?? '') : '', is_array($data['authors'] ?? null) ? $data['authors'] : []);
    $publishers = array_map(fn($p) => is_array($p) ? (string)($p['name'] ?? '') : '', is_array($data['publishers'] ?? null) ? $data['publishers'] : []);
    $cover = is_array($data['cover'] ?? null) ? ($data['cover']['medium'] ?? $data['cover']['large'] ?? $data['cover']['small'] ?? null) : null;
    $book = isbn_make_book(
        $isbn13,
        'openlibrary',
        $title,
        $authors,
        implode('、', array_filter($publishers)),
        is_string($data['publish_date'] ?? null) ? $data['publish_date'] : '',
        is_string($cover) ? $cover : null
    );
    return $book ? ['status' => 'found', 'book' => $book] : ['status' => 'notfound'];
}

function isbn_source_label(?string $source): string
{
    return ISBN_SOURCE_LABELS[$source ?? ''] ?? '賣家手動填寫';
}

/**
 * 中文書（台灣 978-957／978-986／978-626、中國 978-7）的書名若沒有任何漢字，
 * 多半是書目資料庫的羅馬拼音書名（例如 Open Library 的「Kuai ji xue」＝會計學），需要賣家改成實體書上的書名。
 */
function isbn_title_needs_review(string $isbn13, string $title): bool
{
    $chinese = (bool)preg_match('/^(978957|978986|978626|9787)/', $isbn13);
    return $chinese && !preg_match('/\p{Han}/u', $title);
}
