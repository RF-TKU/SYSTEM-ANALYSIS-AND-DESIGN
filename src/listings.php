<?php
declare(strict_types=1);

/**
 * listings 模組：上架、搜尋、商品頁、願望清單媒合的共用函式。
 * 頁面以 require_once __DIR__ . '/../src/listings.php' 載入（會一併載入 isbn.php）。
 */

require_once __DIR__ . '/isbn.php';

/** 賣家可以自行編輯的商品狀態（reserved／sold／taken_down 不可編輯） */
const LISTING_EDITABLE_STATUSES = ['available', 'removed'];

/** 搜尋排序白名單：鍵 => [顯示文字, ORDER BY 子句] */
const LISTING_SORTS = [
    'new'        => ['最新上架', 'p.created_at DESC, p.id DESC'],
    'price_asc'  => ['價格低到高', 'p.price ASC, p.id DESC'],
    'price_desc' => ['價格高到低', 'p.price DESC, p.id DESC'],
];

const LISTING_PER_PAGE = 12;
const WISHLIST_MAX_PER_USER = 50;

/* ------------------------------------------------------------------ */
/* 共用小工具                                                          */
/* ------------------------------------------------------------------ */

/** LIKE 樣式跳脫（% _ \），搭配預處理語句使用 */
function like_escape(string $s): string
{
    return addcslashes($s, '\\%_');
}

/** 比對用：去頭尾空白、合併連續空白 */
function listing_norm(?string $s): string
{
    return trim((string)preg_replace('/\s+/u', ' ', (string)$s));
}

/** 'meetup,shipping' → ['面交', '物流'] */
function listing_trade_labels(?string $set): array
{
    $out = [];
    foreach (array_filter(explode(',', (string)$set)) as $k) {
        $out[] = label(TRADE_METHOD_LABELS, $k);
    }
    return $out;
}

function listing_status_tag(string $status): string
{
    $class = match ($status) {
        'available'  => 'tag-green',
        'reserved'   => 'tag-orange',
        'taken_down' => 'tag-red',
        default      => 'tag-gray',
    };
    return '<span class="tag ' . $class . '">' . e(label(PRODUCT_STATUS_LABELS, $status)) . '</span>';
}

/* ------------------------------------------------------------------ */
/* 商品查詢                                                            */
/* ------------------------------------------------------------------ */

/** 取商品（含賣家資料）；查無回傳 null */
function listing_find(int $id): ?array
{
    return db_one(
        'SELECT p.*, u.nickname AS seller_nickname, u.school AS seller_school, u.department AS seller_department,
                u.status AS seller_status
           FROM products p JOIN users u ON u.id = p.seller_id
          WHERE p.id = ?',
        [$id]
    );
}

/**
 * 商品頁的檢視權限：
 *   removed／taken_down → 只有賣家本人與管理員可看
 *   賣家被封鎖 → 一般人看不到（管理員可看）
 */
function listing_can_view(array $p, ?array $viewer): bool
{
    $isOwner = $viewer !== null && (int)$viewer['id'] === (int)$p['seller_id'];
    $isAdmin = $viewer !== null && $viewer['role'] === 'admin';
    if ($isOwner || $isAdmin) {
        return true;
    }
    if (($p['seller_status'] ?? 'active') !== 'active') {
        return false;
    }
    return !in_array($p['status'], ['removed', 'taken_down'], true);
}

/** 最新上架（首頁用） */
function listing_latest(int $limit = 12): array
{
    return db_all(
        "SELECT p.id, p.isbn13, p.title, p.authors, p.edition, p.cover_url, p.condition_grade, p.has_notes, p.price,
                p.course_name, p.professor, p.school, p.trade_methods, p.created_at, u.nickname AS seller_nickname
           FROM products p JOIN users u ON u.id = p.seller_id
          WHERE p.status = 'available' AND u.status = 'active'
          ORDER BY p.created_at DESC, p.id DESC
          LIMIT ?",
        [$limit]
    );
}

/** 熱門課程（依上架中商品數） */
function listing_hot_courses(int $limit = 8): array
{
    return db_all(
        "SELECT p.course_name, p.professor, COUNT(*) AS cnt
           FROM products p JOIN users u ON u.id = p.seller_id
          WHERE p.status = 'available' AND u.status = 'active' AND p.course_name <> ''
          GROUP BY p.course_name, p.professor
          ORDER BY cnt DESC, MAX(p.created_at) DESC
          LIMIT ?",
        [$limit]
    );
}

/** 同一 ISBN 的其他賣家（上架中、賣家正常），依價格排序 */
function listing_other_sellers(string $isbn13, int $excludeId, int $limit = 20): array
{
    return db_all(
        "SELECT p.id, p.price, p.condition_grade, p.has_notes, p.edition, p.trade_methods, p.created_at, u.nickname AS seller_nickname
           FROM products p JOIN users u ON u.id = p.seller_id
          WHERE p.isbn13 = ? AND p.id <> ? AND p.status = 'available' AND u.status = 'active'
          ORDER BY p.price ASC, p.id ASC
          LIMIT ?",
        [$isbn13, $excludeId, $limit]
    );
}

/** 賣家平均評價（不含被隱藏的評價） */
function listing_seller_rating(int $userId): array
{
    $row = db_one('SELECT AVG(rating) AS avg_rating, COUNT(*) AS cnt FROM reviews WHERE reviewee_id = ? AND is_hidden = 0', [$userId]);
    $cnt = (int)($row['cnt'] ?? 0);
    return ['avg' => $cnt > 0 ? round((float)$row['avg_rating'], 1) : null, 'count' => $cnt];
}

/* ------------------------------------------------------------------ */
/* 搜尋                                                                */
/* ------------------------------------------------------------------ */

/** 從 $_GET 整理搜尋條件（長度限制、白名單） */
function listing_search_filters(array $src): array
{
    $str = function (string $key, int $max) use ($src): string {
        $v = $src[$key] ?? '';
        return is_string($v) ? mb_substr(listing_norm($v), 0, $max) : '';
    };
    $int = function (string $key) use ($src): ?int {
        $v = $src[$key] ?? '';
        return (is_string($v) && preg_match('/^\d{1,6}$/', trim($v))) ? (int)trim($v) : null;
    };
    $condition = is_string($src['condition'] ?? null) ? $src['condition'] : '';
    $trade = is_string($src['trade'] ?? null) ? $src['trade'] : '';
    $sort = is_string($src['sort'] ?? null) ? $src['sort'] : 'new';
    return [
        'q'         => $str('q', 100),
        'course'    => $str('course', 100),
        'professor' => $str('professor', 50),
        'school'    => $str('school', 100),
        'condition' => array_key_exists($condition, CONDITION_LABELS) ? $condition : '',
        'min_price' => $int('min_price'),
        'max_price' => $int('max_price'),
        'trade'     => array_key_exists($trade, TRADE_METHOD_LABELS) ? $trade : '',
        'sort'      => array_key_exists($sort, LISTING_SORTS) ? $sort : 'new',
    ];
}

/** 依搜尋條件組 WHERE（只用預處理參數）；回傳 [where SQL, params, isbn13|null] */
function listing_search_where(array $f): array
{
    $where = ["p.status = 'available'", "u.status = 'active'"];
    $params = [];
    $isbn = $f['q'] !== '' ? normalize_isbn($f['q']) : null;
    if ($isbn !== null) {
        $where[] = 'p.isbn13 = ?';
        $params[] = $isbn;
    } elseif ($f['q'] !== '') {
        $terms = array_slice(array_values(array_filter(explode(' ', $f['q']), fn($t) => $t !== '')), 0, 5);
        foreach ($terms as $t) {
            $where[] = '(p.title LIKE ? OR p.authors LIKE ? OR p.isbn13 LIKE ?)';
            $like = '%' . like_escape($t) . '%';
            $params[] = $like;
            $params[] = $like;
            $params[] = '%' . like_escape(str_replace('-', '', $t)) . '%';
        }
    }
    foreach (['course' => 'p.course_name', 'professor' => 'p.professor', 'school' => 'p.school'] as $key => $col) {
        if ($f[$key] !== '') {
            $where[] = "{$col} LIKE ?";   // $col 來自上面的固定白名單
            $params[] = '%' . like_escape($f[$key]) . '%';
        }
    }
    if ($f['condition'] !== '') {
        $where[] = 'p.condition_grade = ?';
        $params[] = $f['condition'];
    }
    if ($f['min_price'] !== null) {
        $where[] = 'p.price >= ?';
        $params[] = $f['min_price'];
    }
    if ($f['max_price'] !== null) {
        $where[] = 'p.price <= ?';
        $params[] = $f['max_price'];
    }
    if ($f['trade'] !== '') {
        $where[] = 'FIND_IN_SET(?, p.trade_methods) > 0';
        $params[] = $f['trade'];
    }
    return [implode(' AND ', $where), $params, $isbn];
}

/**
 * 搜尋上架中商品。
 * @return array{rows: array, total: int, isbn: ?string, summary: ?array{sellers:int, n:int, min:int, max:int}}
 */
function listing_search(array $f, int $limit, int $offset): array
{
    [$where, $params, $isbn] = listing_search_where($f);
    $order = LISTING_SORTS[$f['sort']][1] ?? LISTING_SORTS['new'][1];
    $from = 'FROM products p JOIN users u ON u.id = p.seller_id WHERE ' . $where;
    $total = (int)db_value('SELECT COUNT(*) ' . $from, $params);
    $rows = $total === 0 ? [] : db_all(
        'SELECT p.id, p.seller_id, p.isbn13, p.title, p.authors, p.publisher, p.edition, p.cover_url, p.condition_grade,
                p.has_notes, p.price, p.course_name, p.professor, p.school, p.trade_methods, p.created_at,
                u.nickname AS seller_nickname '
        . $from . ' ORDER BY ' . $order . ' LIMIT ? OFFSET ?',
        array_merge($params, [$limit, $offset])
    );
    $summary = null;
    if ($isbn !== null && $total > 0) {
        $s = db_one('SELECT COUNT(DISTINCT p.seller_id) AS sellers, COUNT(*) AS n, MIN(p.price) AS min_price, MAX(p.price) AS max_price ' . $from, $params);
        $summary = ['sellers' => (int)$s['sellers'], 'n' => (int)$s['n'], 'min' => (int)$s['min_price'], 'max' => (int)$s['max_price']];
    }
    return ['rows' => $rows, 'total' => $total, 'isbn' => $isbn, 'summary' => $summary];
}

/* ------------------------------------------------------------------ */
/* 上架／編輯表單                                                      */
/* ------------------------------------------------------------------ */

function listing_form_defaults(): array
{
    return [
        'isbn' => '', 'title' => '', 'authors' => '', 'publisher' => '', 'edition' => '',
        'course_name' => '', 'professor' => '', 'condition_grade' => '', 'has_notes' => false,
        'price' => '', 'original_price' => '', 'description' => '', 'trade_methods' => ['meetup'],
        'meetup_location' => '', 'edition_confirmed' => false, 'genuine' => false, 'show_cover' => true,
    ];
}

/** 由商品資料列轉成表單值（編輯頁） */
function listing_form_from_product(array $p): array
{
    return [
        'isbn' => $p['isbn13'], 'title' => $p['title'], 'authors' => $p['authors'], 'publisher' => $p['publisher'],
        'edition' => $p['edition'], 'course_name' => $p['course_name'], 'professor' => $p['professor'],
        'condition_grade' => $p['condition_grade'], 'has_notes' => (bool)$p['has_notes'],
        'price' => (string)$p['price'], 'original_price' => $p['original_price'] !== null ? (string)$p['original_price'] : '',
        'description' => (string)$p['description'], 'trade_methods' => array_values(array_filter(explode(',', (string)$p['trade_methods']))),
        'meetup_location' => $p['meetup_location'], 'edition_confirmed' => true, 'genuine' => true,
        'show_cover' => $p['cover_url'] !== null,
    ];
}

/** 讀取 POST 的表單值（陣列輸入一律過濾成白名單字串） */
function listing_form_input(): array
{
    $tm = $_POST['trade_methods'] ?? [];
    $tm = is_array($tm) ? array_filter($tm, 'is_string') : [];
    $tm = array_values(array_intersect(array_keys(TRADE_METHOD_LABELS), $tm));
    return [
        'isbn'              => input('isbn'),
        'title'             => listing_norm(input('title')),
        'authors'           => listing_norm(input('authors')),
        'publisher'         => listing_norm(input('publisher')),
        'edition'           => listing_norm(input('edition')),
        'course_name'       => listing_norm(input('course_name')),
        'professor'         => listing_norm(input('professor')),
        'condition_grade'   => input('condition_grade'),
        'has_notes'         => input('has_notes') === '1',
        'price'             => input('price'),
        'original_price'    => input('original_price'),
        'description'       => str_replace("\r\n", "\n", input('description')),
        'trade_methods'     => $tm,
        'meetup_location'   => listing_norm(input('meetup_location')),
        'edition_confirmed' => input('edition_confirmed') === '1',
        'genuine'           => input('genuine') === '1',
        'show_cover'        => input('show_cover') === '1',
    ];
}

/**
 * 驗證上架／編輯表單。
 * $mode = 'create'：需要 ISBN、版次確認、正版聲明；'edit'：ISBN 不可改，不再檢查聲明。
 * @return array{0: array<string,string>, 1: array}  [$errors, $data]
 */
function listing_validate(array $f, string $mode = 'create'): array
{
    $errors = [];
    $data = [];
    if ($mode === 'create') {
        if ($f['isbn'] === '') {
            $errors['isbn'] = '請輸入 ISBN';
        } elseif (($isbn = normalize_isbn($f['isbn'])) === null) {
            $errors['isbn'] = 'ISBN 格式錯誤（請輸入 10 碼或 13 碼 ISBN，檢查碼需正確）';
        } else {
            $data['isbn13'] = $isbn;
        }
    }
    foreach ([
        'title' => ['書名', 1, 255], 'authors' => ['作者', 0, 255], 'publisher' => ['出版社', 0, 255],
        'edition' => ['版次', 1, 50], 'course_name' => ['課程名稱', 0, 100], 'professor' => ['授課教授', 0, 50],
        'meetup_location' => ['建議面交地點', 0, 100], 'description' => ['說明', 0, 2000],
    ] as $key => [$name, $min, $max]) {
        if ($p = length_problem($f[$key], $name, $min, $max)) {
            $errors[$key] = $p;
        }
        $data[$key] = $f[$key];
    }
    if ($mode === 'create' && !$f['edition_confirmed']) {
        $errors['edition_confirmed'] = '請確認 ISBN 與版次正確（自動帶入的資料可能有誤，請對照實體書）';
    }
    if (!array_key_exists($f['condition_grade'], CONDITION_LABELS)) {
        $errors['condition_grade'] = '請選擇書況';
    }
    $data['condition_grade'] = $f['condition_grade'];
    $data['has_notes'] = $f['has_notes'] ? 1 : 0;

    $price = parse_price($f['price']);
    if ($price === null) {
        $errors['price'] = $f['price'] === '' ? '請輸入售價' : '售價必須是 1 到 100,000 之間的整數（不可為負數、0 或小數）';
    }
    $data['price'] = $price;
    $data['original_price'] = null;
    if ($f['original_price'] !== '') {
        $orig = parse_price($f['original_price']);
        if ($orig === null) {
            $errors['original_price'] = '原價必須是 1 到 100,000 之間的整數（不知道可留空）';
        }
        $data['original_price'] = $orig;
    }
    if (!$f['trade_methods']) {
        $errors['trade_methods'] = '請至少選擇一種交易方式（面交或物流）';
    }
    $data['trade_methods'] = implode(',', $f['trade_methods']);
    if ($mode === 'create' && !$f['genuine']) {
        $errors['genuine'] = '請勾選正版聲明：本書為正版，非影印本或掃描檔（盜版影印書不得上架）';
    }
    return [$errors, $data];
}

/** 上架時的價格建議（price_suggest 由 notes-price 模組實作；失敗時不影響上架） */
function listing_price_suggestion(string $isbn13, string $condition, ?int $originalPrice): ?array
{
    if ($isbn13 === '' || !array_key_exists($condition, CONDITION_LABELS) || !function_exists('price_suggest')) {
        return null;
    }
    try {
        $s = price_suggest($isbn13, $condition, $originalPrice);
        return is_array($s) ? $s : null;
    } catch (Throwable $e) {
        app_log('warning', 'price_suggest 失敗', ['error' => $e->getMessage()]);
        return null;
    }
}

/* ------------------------------------------------------------------ */
/* 願望清單                                                            */
/* ------------------------------------------------------------------ */

/** 願望在通知或列表中顯示的名稱 */
function wishlist_label(array $w): string
{
    if (trim((string)$w['title_hint']) !== '') {
        return (string)$w['title_hint'];
    }
    if (!empty($w['isbn13'])) {
        return 'ISBN ' . $w['isbn13'];
    }
    return trim($w['course_name'] . '／' . $w['professor'], '／');
}

/**
 * 新商品上架（或重新上架）時通知願望清單相符的使用者。
 * 比對：isbn13 相同，或（course_name 與 professor 都相同且非空）。
 * 不通知賣家本人、被封鎖的使用者；有 max_price 且售價超過不通知；同一人只通知一次。
 * @return int 通知人數
 */
function wishlist_notify_matches(array $product): int
{
    if (($product['status'] ?? 'available') !== 'available') {
        return 0;
    }
    $isbn = (string)($product['isbn13'] ?? '');
    $course = listing_norm($product['course_name'] ?? '');
    $prof = listing_norm($product['professor'] ?? '');
    $price = (int)$product['price'];
    $sellerId = (int)$product['seller_id'];

    $match = ['w.isbn13 = ?'];
    $params = [$sellerId, $price, $isbn];
    if ($course !== '' && $prof !== '') {
        $match[] = "(w.course_name <> '' AND w.professor <> '' AND w.course_name = ? AND w.professor = ?)";
        $params[] = $course;
        $params[] = $prof;
    }
    $wishes = db_all(
        "SELECT w.* FROM wishlists w JOIN users u ON u.id = w.user_id
          WHERE u.status = 'active' AND w.user_id <> ?
            AND (w.max_price IS NULL OR w.max_price >= ?)
            AND (" . implode(' OR ', $match) . ')
          ORDER BY (w.isbn13 IS NULL), w.id',
        $params
    );
    $notified = [];
    foreach ($wishes as $w) {
        $uid = (int)$w['user_id'];
        if (isset($notified[$uid])) {
            continue;
        }
        $notified[$uid] = true;
        notify(
            $uid,
            'wishlist_match',
            '你的願望清單「' . str_limit(wishlist_label($w), 40) . '」有新上架：' . str_limit((string)$product['title'], 60) . '（NT$' . number_format($price) . '）',
            'listing.php?id=' . (int)$product['id']
        );
    }
    return count($notified);
}

/** 目前符合某筆願望的上架商品（不含自己上架的） */
function wishlist_match_where(array $w): array
{
    $match = [];
    $params = [(int)$w['user_id']];
    if (!empty($w['isbn13'])) {
        $match[] = 'p.isbn13 = ?';
        $params[] = $w['isbn13'];
    }
    if ($w['course_name'] !== '' && $w['professor'] !== '') {
        $match[] = '(p.course_name = ? AND p.professor = ?)';
        $params[] = $w['course_name'];
        $params[] = $w['professor'];
    }
    if (!$match) {
        $match[] = '1 = 0';
    }
    $sql = "p.status = 'available' AND u.status = 'active' AND p.seller_id <> ? AND (" . implode(' OR ', $match) . ')';
    if ($w['max_price'] !== null) {
        $sql .= ' AND p.price <= ?';
        $params[] = (int)$w['max_price'];
    }
    return [$sql, $params];
}

function wishlist_match_count(array $w): int
{
    [$where, $params] = wishlist_match_where($w);
    return (int)db_value('SELECT COUNT(*) FROM products p JOIN users u ON u.id = p.seller_id WHERE ' . $where, $params);
}

function wishlist_matches(array $w, int $limit = 10): array
{
    [$where, $params] = wishlist_match_where($w);
    $params[] = $limit;
    return db_all(
        'SELECT p.id, p.isbn13, p.title, p.authors, p.edition, p.cover_url, p.condition_grade, p.has_notes, p.price,
                p.course_name, p.professor, p.trade_methods, u.nickname AS seller_nickname
           FROM products p JOIN users u ON u.id = p.seller_id
          WHERE ' . $where . ' ORDER BY p.price ASC, p.id DESC LIMIT ?',
        $params
    );
}

/* ------------------------------------------------------------------ */
/* 畫面片段                                                            */
/* ------------------------------------------------------------------ */

/** 書籍卡片（搜尋結果、首頁、願望清單共用） */
function listing_card(array $p): string
{
    $meta = [];
    if ($p['edition'] !== '') {
        $meta[] = '<span>' . e($p['edition']) . '</span>';
    }
    $meta[] = '<span>' . e(label(CONDITION_LABELS, $p['condition_grade'])) . '</span>';
    if ((int)$p['has_notes'] === 1) {
        $meta[] = '<span>有筆記劃記</span>';
    }
    $course = '';
    if ($p['course_name'] !== '' || $p['professor'] !== '') {
        $course = '<div class="meta lst-course">' . e(trim($p['course_name'] . ' ' . $p['professor'])) . '</div>';
    }
    return '<a class="book-card lst-card" href="' . e(url('listing.php?id=' . (int)$p['id'])) . '">'
        . cover_img($p['cover_url'], (string)$p['title'])
        . '<div class="info">'
        . '<div class="title">' . e($p['title']) . '</div>'
        . ($p['authors'] !== '' ? '<div class="meta">' . e(str_limit($p['authors'], 40)) . '</div>' : '')
        . '<div class="meta">' . implode('', $meta) . '</div>'
        . $course
        . '<div class="lst-card-foot"><span class="price">' . e(format_price($p['price'])) . '</span>'
        . (isset($p['seller_nickname']) ? '<span class="meta">' . e($p['seller_nickname']) . '</span>' : '')
        . '</div></div></a>';
}

/** 價格建議顯示（伺服器端，沒有 JS 時也看得到） */
function listing_suggestion_html(?array $s): string
{
    if ($s === null || ($s['low'] ?? null) === null || ($s['high'] ?? null) === null) {
        $label = $s['label'] ?? '輸入 ISBN、書況與原價後會顯示建議售價';
        return '<span class="muted">' . e($label) . '</span>';
    }
    return '建議售價 <strong>' . e(format_price($s['low'])) . ' – ' . e(format_price($s['high'])) . '</strong>'
        . ' <span class="muted small">（' . e($s['label'] ?? '') . '）</span>';
}

/**
 * 上架／編輯表單的欄位（sell.php 與 listing-edit.php 共用）。
 * $mode = 'create' 顯示 ISBN 輸入、查詢書目按鈕、版次確認與正版聲明；'edit' 時 ISBN 唯讀。
 * $cover：預覽用封面網址；$lookupMsg：['type'=>'success|warning|error', 'text'=>…]
 */
function listing_form_body(array $form, array $errors, string $mode, ?string $cover, ?string $sourceLabel, ?array $suggestion, ?array $lookupMsg = null): void
{
    $checked = fn(bool $v): string => $v ? ' checked' : '';
    ?>
  <fieldset>
    <legend>書目資料</legend>
    <?php if ($mode === 'create'): ?>
      <div class="form-group">
        <label for="isbn">ISBN（10 碼或 13 碼，書背條碼上方的數字）</label>
        <div class="search-bar">
          <input type="text" id="isbn" name="isbn" value="<?= e($form['isbn']) ?>" inputmode="numeric" maxlength="20" autocomplete="off" placeholder="例如 9789863479406" required>
          <button type="submit" name="action" value="lookup" id="isbn-lookup" class="btn btn-secondary" formnovalidate>查詢書目</button>
        </div>
        <p class="hint">按「查詢書目」會依序查詢 Google Books、Open Library 自動帶入書名、作者與封面；查不到（常見於中文教科書）時請手動填寫。</p>
        <?= field_error($errors, 'isbn') ?>
      </div>
    <?php else: ?>
      <dl class="details lst-fixed-isbn">
        <dt>ISBN-13</dt><dd><?= e($form['isbn']) ?> <span class="muted small">（ISBN 不可修改；ISBN 錯誤請下架後重新上架）</span></dd>
      </dl>
    <?php endif; ?>
    <div id="isbn-status" class="lst-status<?= $lookupMsg ? ' alert alert-' . e($lookupMsg['type']) : '' ?>" role="status" aria-live="polite"><?= $lookupMsg ? e($lookupMsg['text']) : '' ?></div>

    <div class="lst-bib">
      <div class="lst-cover-preview" id="cover-preview">
        <?= cover_img($cover, $form['title'] !== '' ? $form['title'] : '尚無封面', 'cover-lg') ?>
        <p class="hint" id="bib-source"><?= $sourceLabel ? '書目來源：' . e($sourceLabel) : '' ?></p>
      </div>
      <div class="lst-bib-fields">
        <div class="form-group">
          <label for="title">書名</label>
          <input type="text" id="title" name="title" value="<?= e($form['title']) ?>" maxlength="255" required>
          <?= field_error($errors, 'title') ?>
        </div>
        <div class="form-group">
          <label for="authors">作者（選填）</label>
          <input type="text" id="authors" name="authors" value="<?= e($form['authors']) ?>" maxlength="255">
          <?= field_error($errors, 'authors') ?>
        </div>
        <div class="form-group">
          <label for="publisher">出版社（選填）</label>
          <input type="text" id="publisher" name="publisher" value="<?= e($form['publisher']) ?>" maxlength="255">
          <?= field_error($errors, 'publisher') ?>
        </div>
      </div>
    </div>
    <p class="hint">自動帶入的書名或作者有誤時可直接修改，修改後書目來源會標示為「賣家手動填寫」。</p>
    <div class="form-group">
      <label class="checkbox"><input type="checkbox" name="show_cover" value="1"<?= $checked($form['show_cover']) ?>> 顯示書目資料提供的封面（封面與實體書不符時請取消勾選）</label>
    </div>
    <div class="form-group">
      <label for="edition">版次</label>
      <input type="text" id="edition" name="edition" value="<?= e($form['edition']) ?>" maxlength="50" placeholder="例如：第 3 版、7th Edition、2023 修訂版" required>
      <p class="hint">書目資料常查不到版次或版次有誤，請對照書名頁或版權頁填寫。</p>
      <?= field_error($errors, 'edition') ?>
    </div>
    <?php if ($mode === 'create'): ?>
      <div class="form-group">
        <label class="checkbox"><input type="checkbox" name="edition_confirmed" value="1"<?= $checked($form['edition_confirmed']) ?>> 我已確認 ISBN 與版次正確</label>
        <?= field_error($errors, 'edition_confirmed') ?>
      </div>
    <?php endif; ?>
  </fieldset>

  <fieldset>
    <legend>課程資訊（讓同課程的同學找得到）</legend>
    <div class="form-row">
      <div class="form-group">
        <label for="course_name">課程名稱（選填）</label>
        <input type="text" id="course_name" name="course_name" value="<?= e($form['course_name']) ?>" maxlength="100" placeholder="例如：資料庫系統">
        <?= field_error($errors, 'course_name') ?>
      </div>
      <div class="form-group">
        <label for="professor">授課教授（選填）</label>
        <input type="text" id="professor" name="professor" value="<?= e($form['professor']) ?>" maxlength="50" placeholder="例如：王小明">
        <?= field_error($errors, 'professor') ?>
      </div>
    </div>
  </fieldset>

  <fieldset>
    <legend>書況與價格</legend>
    <div class="form-row">
      <div class="form-group">
        <label for="condition_grade">書況</label>
        <select id="condition_grade" name="condition_grade" required>
          <option value="">請選擇</option>
          <?php foreach (CONDITION_LABELS as $k => $v): ?>
            <option value="<?= e($k) ?>"<?= $form['condition_grade'] === $k ? ' selected' : '' ?>><?= e($v) ?></option>
          <?php endforeach; ?>
        </select>
        <?= field_error($errors, 'condition_grade') ?>
      </div>
      <div class="form-group lst-checkbox-cell">
        <label class="checkbox"><input type="checkbox" name="has_notes" value="1"<?= $checked($form['has_notes']) ?>> 書內有筆記或劃記</label>
      </div>
    </div>
    <div class="form-row">
      <div class="form-group">
        <label for="original_price">原價（選填，新臺幣）</label>
        <input type="number" id="original_price" name="original_price" value="<?= e($form['original_price']) ?>" min="1" max="100000" step="1" inputmode="numeric">
        <?= field_error($errors, 'original_price') ?>
      </div>
      <div class="form-group">
        <label for="price">售價（新臺幣，整數）</label>
        <input type="number" id="price" name="price" value="<?= e($form['price']) ?>" min="1" max="100000" step="1" inputmode="numeric" required>
        <?= field_error($errors, 'price') ?>
      </div>
    </div>
    <div class="lst-suggest" id="price-suggestion" aria-live="polite"><?= listing_suggestion_html($suggestion) ?></div>
  </fieldset>

  <fieldset>
    <legend>交易方式</legend>
    <div class="form-group">
      <div class="row">
        <?php foreach (TRADE_METHOD_LABELS as $k => $v): ?>
          <label class="checkbox"><input type="checkbox" name="trade_methods[]" value="<?= e($k) ?>"<?= $checked(in_array($k, $form['trade_methods'], true)) ?>> <?= e($v) ?></label>
        <?php endforeach; ?>
      </div>
      <p class="hint">平台不經手金流，付款方式由買賣雙方在訂單中約定。</p>
      <?= field_error($errors, 'trade_methods') ?>
    </div>
    <div class="form-group">
      <label for="meetup_location">建議面交地點（選填）</label>
      <input type="text" id="meetup_location" name="meetup_location" value="<?= e($form['meetup_location']) ?>" maxlength="100" placeholder="請選擇校園內公開場所，例如：圖書館一樓大廳">
      <?= field_error($errors, 'meetup_location') ?>
    </div>
    <div class="form-group">
      <label for="description">說明（選填）</label>
      <textarea id="description" name="description" maxlength="2000" placeholder="書況細節、是否附光碟或解答本等"><?= e($form['description']) ?></textarea>
      <?= field_error($errors, 'description') ?>
    </div>
  </fieldset>

  <?php if ($mode === 'create'): ?>
    <div class="alert alert-warning lst-declare">
      <label class="checkbox"><input type="checkbox" name="genuine" value="1"<?= $checked($form['genuine']) ?>> <span><strong>正版聲明：</strong>本書為正版，非影印本或掃描檔。我了解盜版影印書不得上架，經檢舉查證屬實會被下架並可能被停權。</span></label>
      <?= field_error($errors, 'genuine') ?>
    </div>
  <?php endif; ?>
<?php
}
