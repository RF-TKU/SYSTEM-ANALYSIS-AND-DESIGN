<?php
declare(strict_types=1);

/**
 * 訂單模組（orders）：下單、訂單查詢、狀態轉換、訂單留言。
 *
 * 狀態：pending 待確認 → confirmed 已確認 → completed 已完成 / cancelled 已取消
 * 平台不經手金流（部署決策 #5）：只記錄雙方約定的交易方式與付款方式。
 *
 * 防競態：所有會改狀態的函式都在 db_transaction 中「先鎖商品、再鎖訂單」（SELECT … FOR UPDATE，
 * 鎖定順序固定，避免死結），再以條件式 UPDATE（WHERE id = ? AND status = '…'）更新；
 * 影響列數不符就丟出 OrderException，整筆交易 rollback。
 *
 * 頁面用法：require_once __DIR__ . '/../src/orders.php';
 * 函式失敗時丟出 OrderException（訊息可直接顯示給使用者）。
 */

final class OrderException extends RuntimeException
{
}

const ORDER_MESSAGE_MAX = 1000;
const ORDER_CANCEL_REASON_MAX = 200;
const ORDER_PAYMENT_NOTE_MAX = 100;
const ORDER_TRADE_NOTE_MAX = 255;
const ORDER_OPEN_STATUSES = ['pending', 'confirmed'];
const ORDER_AUTO_CANCEL_REASON = '賣家已與其他買家成交';
const ORDER_STALE_MESSAGE = '訂單狀態已被更新，請重新整理頁面後再試';

/** 付款方式只能搭配特定交易方式（面交付現只能面交、貨到付款只能物流） */
const ORDER_PAYMENT_REQUIRES_TRADE = ['cash' => 'meetup', 'cod' => 'shipping'];

/** 訂單狀態標籤（回傳已跳脫的 HTML） */
function order_status_tag(string $status): string
{
    $class = ['pending' => 'tag-orange', 'confirmed' => 'tag-blue', 'completed' => 'tag-green', 'cancelled' => 'tag-gray'][$status] ?? '';
    return '<span class="tag ' . e($class) . '">' . e(label(ORDER_STATUS_LABELS, $status)) . '</span>';
}

/** 商品接受的交易方式（products.trade_methods 是 SET，例如 'meetup,shipping'） */
function order_trade_methods(array $product): array
{
    $list = array_map('trim', explode(',', (string)($product['trade_methods'] ?? '')));
    return array_values(array_intersect(array_keys(TRADE_METHOD_LABELS), $list));
}

/** 訂單（含商品與雙方暱稱）；查無資料回傳 null */
function order_find(int $id): ?array
{
    return db_one(
        'SELECT o.*,
                p.title AS product_title, p.isbn13 AS product_isbn13, p.authors AS product_authors,
                p.edition AS product_edition, p.cover_url AS product_cover_url,
                p.condition_grade AS product_condition, p.status AS product_status,
                b.nickname AS buyer_nickname, b.status AS buyer_status,
                s.nickname AS seller_nickname, s.status AS seller_status,
                cu.nickname AS cancelled_by_nickname
           FROM orders o
           JOIN products p ON p.id = o.product_id
           JOIN users b ON b.id = o.buyer_id
           JOIN users s ON s.id = o.seller_id
      LEFT JOIN users cu ON cu.id = o.cancelled_by
          WHERE o.id = ?',
        [$id]
    );
}

/** 使用者在訂單中的身分：'buyer'、'seller' 或 null（非當事人） */
function order_role(array $order, int $userId): ?string
{
    if ((int)$order['buyer_id'] === $userId) {
        return 'buyer';
    }
    if ((int)$order['seller_id'] === $userId) {
        return 'seller';
    }
    return null;
}

/** 訂單的另一方 user id */
function order_other_party(array $order, int $userId): int
{
    return (int)$order['buyer_id'] === $userId ? (int)$order['seller_id'] : (int)$order['buyer_id'];
}

/** 通知訊息裡用的短書名 */
function order_short_title(array $orderOrProduct): string
{
    return str_limit((string)($orderOrProduct['product_title'] ?? $orderOrProduct['title'] ?? ''), 30);
}

/**
 * 商品目前不能由 $buyerId 下單的原因；可以下單時回傳 null。
 * $product 需含 seller_status（users.status）。重複下單另由 order_open_for() 檢查。
 */
function order_block_reason(array $product, int $buyerId): ?string
{
    if ((int)$product['seller_id'] === $buyerId) {
        return '不能購買自己上架的商品';
    }
    if (($product['seller_status'] ?? 'active') !== 'active') {
        return '賣家帳號已停權，此商品目前無法下單';
    }
    if ($product['status'] !== 'available') {
        return '此商品目前為「' . label(PRODUCT_STATUS_LABELS, $product['status']) . '」，無法下單';
    }
    return null;
}

/** 買家對該商品尚未結束（待確認／已確認）的訂單 */
function order_open_for(int $productId, int $buyerId): ?array
{
    return db_one(
        "SELECT * FROM orders WHERE product_id = ? AND buyer_id = ? AND status IN ('pending','confirmed') ORDER BY id DESC LIMIT 1",
        [$productId, $buyerId]
    );
}

/**
 * 驗證下單表單。回傳 [$data, $errors]；$errors 以欄位名稱為 key。
 * $raw：trade_method、payment_method、payment_note、trade_note、message（字串）
 */
function order_validate_input(array $product, array $raw): array
{
    $get = fn(string $k): string => is_string($raw[$k] ?? null) ? trim($raw[$k]) : '';
    $data = [
        'trade_method'   => $get('trade_method'),
        'payment_method' => $get('payment_method'),
        'payment_note'   => $get('payment_note'),
        'trade_note'     => $get('trade_note'),
        'message'        => $get('message'),
    ];
    $errors = [];
    if (!in_array($data['trade_method'], order_trade_methods($product), true)) {
        $errors['trade_method'] = '請選擇賣家接受的交易方式';
    }
    if (!array_key_exists($data['payment_method'], PAYMENT_METHOD_LABELS)) {
        $errors['payment_method'] = '請選擇付款方式';
    } elseif (!isset($errors['trade_method'])
        && isset(ORDER_PAYMENT_REQUIRES_TRADE[$data['payment_method']])
        && ORDER_PAYMENT_REQUIRES_TRADE[$data['payment_method']] !== $data['trade_method']) {
        $errors['payment_method'] = '「' . PAYMENT_METHOD_LABELS[$data['payment_method']] . '」只適用於'
            . TRADE_METHOD_LABELS[ORDER_PAYMENT_REQUIRES_TRADE[$data['payment_method']]] . '，請改選其他付款方式';
    }
    if ($data['payment_method'] === 'other' && $data['payment_note'] === '') {
        $errors['payment_note'] = '付款方式選「其他」時，請在付款備註說明';
    } elseif ($p = length_problem($data['payment_note'], '付款備註', 0, ORDER_PAYMENT_NOTE_MAX)) {
        $errors['payment_note'] = $p;
    }
    if ($p = length_problem($data['trade_note'], '交易備註', 0, ORDER_TRADE_NOTE_MAX)) {
        $errors['trade_note'] = $p;
    }
    if ($p = length_problem($data['message'], '給賣家的留言', 0, ORDER_MESSAGE_MAX)) {
        $errors['message'] = $p;
    }
    return [$data, $errors];
}

/**
 * 建立待確認訂單（價格為當下售價快照），寫入第一則留言並通知賣家。回傳訂單 id。
 * 在交易中鎖住商品再檢查狀態、賣家、重複下單、交易方式，避免同時下單的競態。
 * $data 為 order_validate_input() 驗證過的資料。
 */
function order_create(int $buyerId, int $productId, array $data): int
{
    return db_transaction(function () use ($buyerId, $productId, $data): int {
        $product = db_one('SELECT * FROM products WHERE id = ? FOR UPDATE', [$productId]);
        if ($product === null) {
            throw new OrderException('找不到這個商品');
        }
        $product['seller_status'] = (string)db_value('SELECT status FROM users WHERE id = ?', [(int)$product['seller_id']]);
        if ($reason = order_block_reason($product, $buyerId)) {
            throw new OrderException($reason);
        }
        if (order_open_for($productId, $buyerId)) {
            throw new OrderException('您已經對此商品下單，訂單尚未結束，請勿重複下單');
        }
        if (!in_array($data['trade_method'], order_trade_methods($product), true)) {
            throw new OrderException('賣家不接受這種交易方式');
        }
        $orderId = db_insert(
            'INSERT INTO orders (product_id, buyer_id, seller_id, price, trade_method, payment_method, payment_note, trade_note, status)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$productId, $buyerId, (int)$product['seller_id'], (int)$product['price'], $data['trade_method'],
             $data['payment_method'], $data['payment_note'], $data['trade_note'], 'pending']
        );
        if (($data['message'] ?? '') !== '') {
            db_insert('INSERT INTO order_messages (order_id, sender_id, body) VALUES (?, ?, ?)', [$orderId, $buyerId, $data['message']]);
        }
        $buyerName = (string)db_value('SELECT nickname FROM users WHERE id = ?', [$buyerId]);
        notify(
            (int)$product['seller_id'],
            'order_new',
            '「' . $buyerName . '」想購買您的「' . order_short_title($product) . '」（' . label(TRADE_METHOD_LABELS, $data['trade_method']) . '），請確認訂單',
            'order.php?id=' . $orderId
        );
        return $orderId;
    });
}

/** 訂單留言（依時間排序，含發言者暱稱） */
function order_messages(int $orderId): array
{
    return db_all(
        'SELECT m.id, m.sender_id, m.body, m.created_at, u.nickname AS sender_nickname
           FROM order_messages m JOIN users u ON u.id = m.sender_id
          WHERE m.order_id = ? ORDER BY m.created_at, m.id',
        [$orderId]
    );
}

/** 新增訂單留言並通知對方。只有買賣雙方可以留言。 */
function order_add_message(array $order, int $senderId, string $body): int
{
    $role = order_role($order, $senderId);
    if ($role === null) {
        throw new OrderException('只有買賣雙方可以留言');
    }
    if ($p = length_problem($body, '留言', 1, ORDER_MESSAGE_MAX)) {
        throw new OrderException($p);
    }
    return db_transaction(function () use ($order, $senderId, $body, $role): int {
        $id = db_insert('INSERT INTO order_messages (order_id, sender_id, body) VALUES (?, ?, ?)', [(int)$order['id'], $senderId, $body]);
        $name = $role === 'buyer' ? $order['buyer_nickname'] : $order['seller_nickname'];
        notify(
            order_other_party($order, $senderId),
            'order_message',
            '「' . $name . '」在訂單「' . order_short_title($order) . '」留言：' . str_limit($body, 40),
            'order.php?id=' . (int)$order['id'] . '#messages'
        );
        return $id;
    });
}

/**
 * 交易中使用：依「商品 → 訂單」順序上鎖並回傳 [$order, $product]。
 * 必須在 db_transaction() 的 callback 內呼叫。
 */
function order_lock_for_update(int $orderId): array
{
    $productId = db_value('SELECT product_id FROM orders WHERE id = ?', [$orderId]);
    if ($productId === null) {
        throw new OrderException('找不到這筆訂單');
    }
    $product = db_one('SELECT * FROM products WHERE id = ? FOR UPDATE', [(int)$productId]);
    $order = db_one('SELECT * FROM orders WHERE id = ? FOR UPDATE', [$orderId]);
    if ($product === null || $order === null) {
        throw new OrderException('找不到這筆訂單');
    }
    $order['product_title'] = $product['title'];
    return [$order, $product];
}

function order_actor_name(int $userId): string
{
    return (string)db_value('SELECT nickname FROM users WHERE id = ?', [$userId]);
}

/**
 * 賣家確認訂單：pending → confirmed，商品 available → reserved，
 * 同商品其他待確認訂單自動取消並通知那些買家。回傳自動取消的訂單數。
 */
function order_confirm(int $orderId, int $actorId): int
{
    return db_transaction(function () use ($orderId, $actorId): int {
        [$order, $product] = order_lock_for_update($orderId);
        if ((int)$order['seller_id'] !== $actorId) {
            throw new OrderException('只有賣家可以確認訂單');
        }
        if ($order['status'] !== 'pending') {
            throw new OrderException('此訂單目前為「' . label(ORDER_STATUS_LABELS, $order['status']) . '」，只有「待確認」的訂單可以確認');
        }
        if ($product['status'] !== 'available') {
            throw new OrderException('商品目前為「' . label(PRODUCT_STATUS_LABELS, $product['status']) . '」，無法確認訂單；如無法交易請婉拒此訂單');
        }
        if (db_exec("UPDATE orders SET status = 'confirmed', confirmed_at = NOW() WHERE id = ? AND status = 'pending' AND seller_id = ?", [$orderId, $actorId]) !== 1) {
            throw new OrderException(ORDER_STALE_MESSAGE);
        }
        if (db_exec("UPDATE products SET status = 'reserved' WHERE id = ? AND status = 'available'", [(int)$product['id']]) !== 1) {
            throw new OrderException(ORDER_STALE_MESSAGE);
        }
        $title = order_short_title($order);
        $others = db_all("SELECT id, buyer_id FROM orders WHERE product_id = ? AND status = 'pending' AND id <> ? FOR UPDATE", [(int)$product['id'], $orderId]);
        $cancelled = 0;
        foreach ($others as $other) {
            $n = db_exec(
                "UPDATE orders SET status = 'cancelled', cancelled_by = ?, cancel_reason = ?, cancelled_at = NOW() WHERE id = ? AND status = 'pending'",
                [$actorId, ORDER_AUTO_CANCEL_REASON, (int)$other['id']]
            );
            if ($n === 1) {
                $cancelled++;
                notify((int)$other['buyer_id'], 'order_cancelled', '您對「' . $title . '」的訂單已自動取消：' . ORDER_AUTO_CANCEL_REASON, 'order.php?id=' . (int)$other['id']);
            }
        }
        notify((int)$order['buyer_id'], 'order_confirmed', '賣家已確認您的訂單「' . $title . '」，請依約定完成交易', 'order.php?id=' . $orderId);
        return $cancelled;
    });
}

/**
 * 完成交易（買家或賣家皆可）：confirmed → completed，商品 → sold，
 * 成交價寫入 price_records（G3 價格建議的歷史資料，只有完成的訂單才寫入）。
 */
function order_complete(int $orderId, int $actorId): void
{
    db_transaction(function () use ($orderId, $actorId): void {
        [$order, $product] = order_lock_for_update($orderId);
        if (order_role($order, $actorId) === null) {
            throw new OrderException('只有買賣雙方可以完成交易');
        }
        if ($order['status'] !== 'confirmed') {
            throw new OrderException('此訂單目前為「' . label(ORDER_STATUS_LABELS, $order['status']) . '」，只有「已確認」的訂單可以完成交易');
        }
        if (db_exec("UPDATE orders SET status = 'completed', completed_at = NOW() WHERE id = ? AND status = 'confirmed'", [$orderId]) !== 1) {
            throw new OrderException(ORDER_STALE_MESSAGE);
        }
        db_exec("UPDATE products SET status = 'sold' WHERE id = ? AND status IN ('available','reserved')", [(int)$product['id']]);
        db_insert(
            "INSERT INTO price_records (isbn13, price, condition_grade, source, order_id, sold_at) VALUES (?, ?, ?, 'order', ?, NOW())",
            [$product['isbn13'], (int)$order['price'], $product['condition_grade'], $orderId]
        );
        notify(
            order_other_party($order, $actorId),
            'order_completed',
            '「' . order_actor_name($actorId) . '」已將訂單「' . order_short_title($order) . '」標記為完成，歡迎給對方評價',
            'order.php?id=' . $orderId
        );
    });
}

/**
 * 取消訂單（需原因）：
 *   pending   → 賣家「婉拒」或買家「取消」
 *   confirmed → 任一方取消，商品回到 available
 */
function order_cancel(int $orderId, int $actorId, string $reason): void
{
    $reason = trim($reason);
    if ($p = length_problem($reason, '取消原因', 1, ORDER_CANCEL_REASON_MAX)) {
        throw new OrderException($p);
    }
    db_transaction(function () use ($orderId, $actorId, $reason): void {
        [$order, $product] = order_lock_for_update($orderId);
        $role = order_role($order, $actorId);
        if ($role === null) {
            throw new OrderException('只有買賣雙方可以取消訂單');
        }
        $from = $order['status'];
        if (!in_array($from, ORDER_OPEN_STATUSES, true)) {
            throw new OrderException('此訂單已「' . label(ORDER_STATUS_LABELS, $from) . '」，無法取消');
        }
        $n = db_exec(
            "UPDATE orders SET status = 'cancelled', cancelled_by = ?, cancel_reason = ?, cancelled_at = NOW() WHERE id = ? AND status = ?",
            [$actorId, $reason, $orderId, $from]
        );
        if ($n !== 1) {
            throw new OrderException(ORDER_STALE_MESSAGE);
        }
        if ($from === 'confirmed') {
            db_exec("UPDATE products SET status = 'available' WHERE id = ? AND status = 'reserved'", [(int)$product['id']]);
        }
        $title = order_short_title($order);
        $message = ($from === 'pending' && $role === 'seller')
            ? '賣家婉拒了您的訂單「' . $title . '」：' . $reason
            : '「' . order_actor_name($actorId) . '」取消了訂單「' . $title . '」：' . $reason;
        notify(order_other_party($order, $actorId), 'order_cancelled', $message, 'order.php?id=' . $orderId);
    });
}

/**
 * 跨模組用：商品被賣家下架（removed）或管理員違規下架（taken_down）時，
 * 取消該商品所有未結束（待確認／已確認）的訂單並通知買家；不改商品狀態（由呼叫端負責）。
 * 可在呼叫端自己的 db_transaction 內呼叫（不會巢狀開啟交易）。回傳取消的訂單數。
 * $actorId：執行下架的人（賣家或管理員）；null 代表系統。
 */
function order_cancel_open_for_product(int $productId, string $reason, ?int $actorId = null): int
{
    $reason = mb_substr(trim($reason) !== '' ? trim($reason) : '商品已下架', 0, ORDER_CANCEL_REASON_MAX);
    $run = function () use ($productId, $reason, $actorId): int {
        $title = order_short_title(['title' => (string)db_value('SELECT title FROM products WHERE id = ?', [$productId])]);
        $open = db_all("SELECT id, buyer_id FROM orders WHERE product_id = ? AND status IN ('pending','confirmed') FOR UPDATE", [$productId]);
        $n = 0;
        foreach ($open as $o) {
            $changed = db_exec(
                "UPDATE orders SET status = 'cancelled', cancelled_by = ?, cancel_reason = ?, cancelled_at = NOW() WHERE id = ? AND status IN ('pending','confirmed')",
                [$actorId, $reason, (int)$o['id']]
            );
            if ($changed === 1) {
                $n++;
                notify((int)$o['buyer_id'], 'order_cancelled', '您對「' . $title . '」的訂單已取消：' . $reason, 'order.php?id=' . (int)$o['id']);
            }
        }
        return $n;
    };
    return db()->inTransaction() ? $run() : db_transaction($run);
}

/**
 * 取消某使用者（買方或賣方）所有 pending／confirmed 訂單並通知交易對方（帳號被封鎖時使用）。
 * 已確認的訂單被取消時，交易中（reserved）的商品改回 available。鎖定順序：先商品、再訂單。
 */
function order_cancel_open_for_user(int $userId, string $reason, ?int $actorId = null): int
{
    $reason = mb_substr(trim($reason) !== '' ? trim($reason) : '交易對方帳號已停權', 0, ORDER_CANCEL_REASON_MAX);
    $run = function () use ($userId, $reason, $actorId): int {
        $rows = db_all(
            "SELECT id, product_id FROM orders WHERE (buyer_id = ? OR seller_id = ?) AND status IN ('pending','confirmed') ORDER BY product_id, id",
            [$userId, $userId]
        );
        $n = 0;
        foreach ($rows as $r) {
            $p = db_one('SELECT id, title, status FROM products WHERE id = ? FOR UPDATE', [(int)$r['product_id']]);
            $o = db_one('SELECT id, buyer_id, seller_id, status FROM orders WHERE id = ? FOR UPDATE', [(int)$r['id']]);
            if ($o === null || !in_array($o['status'], ['pending', 'confirmed'], true)) {
                continue;
            }
            $changed = db_exec(
                "UPDATE orders SET status = 'cancelled', cancelled_by = ?, cancel_reason = ?, cancelled_at = NOW() WHERE id = ? AND status IN ('pending','confirmed')",
                [$actorId, $reason, (int)$o['id']]
            );
            if ($changed !== 1) {
                continue;
            }
            if ($o['status'] === 'confirmed' && $p !== null && $p['status'] === 'reserved') {
                db_exec("UPDATE products SET status = 'available' WHERE id = ? AND status = 'reserved'", [(int)$p['id']]);
            }
            $other = (int)$o['buyer_id'] === $userId ? (int)$o['seller_id'] : (int)$o['buyer_id'];
            notify($other, 'order_cancelled', '「' . order_short_title(['title' => $p['title'] ?? '']) . '」的訂單已取消：' . $reason, 'order.php?id=' . (int)$o['id']);
            $n++;
        }
        return $n;
    };
    return db()->inTransaction() ? $run() : db_transaction($run);
}

/** 訂單列表：$side = 'buy'（我買的）或 'sell'（我賣的）；$status 為 null 時不篩選 */
function orders_for_user(int $userId, string $side, ?string $status, int $limit, int $offset): array
{
    // 欄位名稱來自白名單，不含使用者輸入
    [$mine, $other] = $side === 'sell' ? ['seller_id', 'buyer_id'] : ['buyer_id', 'seller_id'];
    $sql = "SELECT o.id, o.product_id, o.price, o.status, o.trade_method, o.created_at, o.confirmed_at, o.completed_at, o.cancelled_at,
                   p.title AS product_title, p.cover_url AS product_cover_url,
                   u.id AS other_id, u.nickname AS other_nickname
              FROM orders o
              JOIN products p ON p.id = o.product_id
              JOIN users u ON u.id = o.{$other}
             WHERE o.{$mine} = ?";
    $params = [$userId];
    if ($status !== null) {
        $sql .= ' AND o.status = ?';
        $params[] = $status;
    }
    $sql .= ' ORDER BY o.created_at DESC, o.id DESC LIMIT ? OFFSET ?';
    $params[] = $limit;
    $params[] = $offset;
    return db_all($sql, $params);
}

/** 各狀態的訂單數：['pending'=>n, …, 'all'=>n] */
function orders_status_counts(int $userId, string $side): array
{
    $mine = $side === 'sell' ? 'seller_id' : 'buyer_id';
    $counts = array_fill_keys(array_keys(ORDER_STATUS_LABELS), 0);
    foreach (db_all("SELECT status, COUNT(*) AS n FROM orders WHERE {$mine} = ? GROUP BY status", [$userId]) as $row) {
        $counts[$row['status']] = (int)$row['n'];
    }
    $counts['all'] = array_sum($counts);
    return $counts;
}

/** 使用者以買家／賣家身分完成的交易數 */
function orders_completed_counts(int $userId): array
{
    $row = db_one(
        "SELECT SUM(buyer_id = ?) AS as_buyer, SUM(seller_id = ?) AS as_seller
           FROM orders WHERE status = 'completed' AND (buyer_id = ? OR seller_id = ?)",
        [$userId, $userId, $userId, $userId]
    );
    return ['buyer' => (int)($row['as_buyer'] ?? 0), 'seller' => (int)($row['as_seller'] ?? 0)];
}
