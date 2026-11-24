<?php
declare(strict_types=1);

/**
 * 雙向評價（orders 模組）。
 * 規則（A8）：只有 completed 或 cancelled 的訂單可以評價；買賣雙方各評一次（UNIQUE order_id + reviewer_id）；
 * 被管理員隱藏（is_hidden = 1）的評價不列入平均、不在公開頁顯示。
 *
 * 頁面用法：require_once __DIR__ . '/../src/reviews.php';
 * 函式失敗時丟出 ReviewException（訊息可直接顯示給使用者）。
 */

final class ReviewException extends RuntimeException
{
}

const REVIEW_COMMENT_MAX = 500;
const REVIEWABLE_ORDER_STATUSES = ['completed', 'cancelled'];
const REVIEW_ROLE_LABELS = ['buyer' => '買家', 'seller' => '賣家'];
const REVIEW_NOT_ALLOWED_STATUS = '只有已完成或已取消的訂單可以評價';

/** 平均評價與評價數（排除被隱藏的評價）：['avg' => ?float, 'count' => int] */
function user_rating_summary(int $userId): array
{
    $row = db_one('SELECT AVG(rating) AS avg_rating, COUNT(*) AS n FROM reviews WHERE reviewee_id = ? AND is_hidden = 0', [$userId]);
    $count = (int)($row['n'] ?? 0);
    return ['avg' => $count > 0 ? round((float)$row['avg_rating'], 2) : null, 'count' => $count];
}

/** 各星等的評價數（排除隱藏）：[5 => n, 4 => n, …, 1 => n] */
function user_rating_distribution(int $userId): array
{
    $dist = [5 => 0, 4 => 0, 3 => 0, 2 => 0, 1 => 0];
    foreach (db_all('SELECT rating, COUNT(*) AS n FROM reviews WHERE reviewee_id = ? AND is_hidden = 0 GROUP BY rating', [$userId]) as $row) {
        $dist[(int)$row['rating']] = (int)$row['n'];
    }
    return $dist;
}

/** 星等輸入：只接受 1–5 的整數字串，否則回傳 null */
function review_parse_rating(string $raw): ?int
{
    $raw = trim($raw);
    return preg_match('/^[1-5]$/', $raw) ? (int)$raw : null;
}

/** 某筆訂單的所有評價（含隱藏的；顯示時由頁面處理），附評價者暱稱 */
function reviews_for_order(int $orderId): array
{
    return db_all(
        'SELECT r.*, u.nickname AS reviewer_nickname
           FROM reviews r JOIN users u ON u.id = r.reviewer_id
          WHERE r.order_id = ? ORDER BY r.created_at, r.id',
        [$orderId]
    );
}

/** 公開頁用：使用者收到的評價（不含隱藏的），附評價者暱稱 */
function reviews_for_user(int $userId, int $limit = 20, int $offset = 0): array
{
    return db_all(
        'SELECT r.id, r.order_id, r.reviewer_id, r.reviewer_role, r.rating, r.comment, r.created_at, u.nickname AS reviewer_nickname
           FROM reviews r JOIN users u ON u.id = r.reviewer_id
          WHERE r.reviewee_id = ? AND r.is_hidden = 0
          ORDER BY r.created_at DESC, r.id DESC LIMIT ? OFFSET ?',
        [$userId, $limit, $offset]
    );
}

function review_exists(int $orderId, int $reviewerId): bool
{
    return db_value('SELECT 1 FROM reviews WHERE order_id = ? AND reviewer_id = ?', [$orderId, $reviewerId]) !== null;
}

/** 不能評價的原因；可以評價時回傳 null。$order 需含 id、buyer_id、seller_id、status。 */
function review_block_reason(array $order, int $userId): ?string
{
    if ((int)$order['buyer_id'] !== $userId && (int)$order['seller_id'] !== $userId) {
        return '只有這筆訂單的買賣雙方可以評價';
    }
    if (!in_array($order['status'], REVIEWABLE_ORDER_STATUSES, true)) {
        return REVIEW_NOT_ALLOWED_STATUS;
    }
    if (review_exists((int)$order['id'], $userId)) {
        return '您已經評價過這筆訂單，每筆訂單只能評價一次';
    }
    return null;
}

/**
 * 新增評價（受評者為訂單另一方），並通知對方。回傳評價 id。
 * 重複送出時由 UNIQUE(order_id, reviewer_id) 擋下並轉成 ReviewException。
 */
function review_create(int $orderId, int $reviewerId, int $rating, string $comment): int
{
    if ($rating < 1 || $rating > 5) {
        throw new ReviewException('請選擇 1 到 5 顆星');
    }
    $comment = trim($comment);
    if ($p = length_problem($comment, '評語', 0, REVIEW_COMMENT_MAX)) {
        throw new ReviewException($p);
    }
    $order = db_one(
        'SELECT o.id, o.buyer_id, o.seller_id, o.status, p.title AS product_title
           FROM orders o JOIN products p ON p.id = o.product_id WHERE o.id = ?',
        [$orderId]
    );
    if ($order === null) {
        throw new ReviewException('找不到這筆訂單');
    }
    if ($reason = review_block_reason($order, $reviewerId)) {
        throw new ReviewException($reason);
    }
    $isBuyer = (int)$order['buyer_id'] === $reviewerId;
    $revieweeId = $isBuyer ? (int)$order['seller_id'] : (int)$order['buyer_id'];
    try {
        return db_transaction(function () use ($order, $reviewerId, $revieweeId, $isBuyer, $rating, $comment): int {
            $id = db_insert(
                'INSERT INTO reviews (order_id, reviewer_id, reviewee_id, reviewer_role, rating, comment) VALUES (?, ?, ?, ?, ?, ?)',
                [(int)$order['id'], $reviewerId, $revieweeId, $isBuyer ? 'buyer' : 'seller', $rating, $comment]
            );
            $name = (string)db_value('SELECT nickname FROM users WHERE id = ?', [$reviewerId]);
            notify(
                $revieweeId,
                'review_received',
                '「' . $name . '」在訂單「' . str_limit((string)$order['product_title'], 30) . '」給您 ' . $rating . ' 顆星評價',
                'order.php?id=' . (int)$order['id'] . '#reviews'
            );
            return $id;
        });
    } catch (PDOException $e) {
        if ($e->getCode() === '23000') {
            throw new ReviewException('您已經評價過這筆訂單，每筆訂單只能評價一次');
        }
        throw $e;
    }
}
