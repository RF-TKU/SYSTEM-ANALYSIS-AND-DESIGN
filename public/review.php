<?php
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/reviews.php';

// 送出評價（只接受 POST）：只有已完成或已取消的訂單、買賣雙方各一次、1–5 星

if (!is_post()) {
    header('Allow: POST');
    abort(405, '評價請從訂單頁送出');
}

$user = require_login();
$uid = (int)$user['id'];

$orderId = input_int('order_id');
if ($orderId === null || $orderId <= 0) {
    abort(404);
}
$order = db_one('SELECT id, buyer_id, seller_id, status FROM orders WHERE id = ?', [$orderId]);
if ($order === null) {
    abort(404);
}
if ((int)$order['buyer_id'] !== $uid && (int)$order['seller_id'] !== $uid) {
    abort(403, '只有這筆訂單的買賣雙方可以評價');
}

$ratingRaw = input('rating');
$comment = input('comment');
$rating = review_parse_rating($ratingRaw);

$error = review_block_reason($order, $uid);
if ($error === null && $rating === null) {
    $error = '請選擇 1 到 5 顆星';
}
if ($error === null && ($p = length_problem($comment, '評語', 0, REVIEW_COMMENT_MAX))) {
    $error = $p;
}
if ($error === null) {
    try {
        review_create($orderId, $uid, $rating, $comment);
        flash('success', '已送出評價，謝謝！');
        redirect('order.php?id=' . $orderId . '#reviews');
    } catch (ReviewException $e) {
        $error = $e->getMessage();
    }
}

// 失敗：保留草稿，回訂單頁顯示錯誤（PRG）
$_SESSION['_review_draft'] = ['order_id' => $orderId, 'rating' => $rating !== null ? (string)$rating : '', 'comment' => mb_substr($comment, 0, REVIEW_COMMENT_MAX * 2)];
flash('error', $error);
redirect('order.php?id=' . $orderId . '#reviews');
