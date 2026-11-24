<?php
declare(strict_types=1);

/**
 * 站內通知。$link 為站內相對路徑（例如 'order.php?id=5'），顯示時會經過 url()。
 * type 建議值：wishlist_match、order_new、order_confirmed、order_completed、order_cancelled、
 *              order_message、review_received、report_result、appeal_result、account、content_takedown
 */
function notify(int $userId, string $type, string $message, ?string $link = null): void
{
    db_insert(
        'INSERT INTO notifications (user_id, type, message, link) VALUES (?, ?, ?, ?)',
        [$userId, mb_substr($type, 0, 30), mb_substr($message, 0, 255), $link !== null ? mb_substr(safe_next($link, ''), 0, 255) : null]
    );
}

function unread_notification_count(int $userId): int
{
    return (int)db_value('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0', [$userId]);
}
