<?php
declare(strict_types=1);

/** 全站共用的狀態與選項文字（繁體中文）。新增選項時同步更新 database/schema.sql 的 ENUM。 */

const CONDITION_LABELS = [
    'new'      => '全新',
    'like_new' => '近全新',
    'good'     => '良好（少量使用痕跡）',
    'fair'     => '普通（明顯使用痕跡）',
    'poor'     => '堪用',
];

const TRADE_METHOD_LABELS = [
    'meetup'   => '面交',
    'shipping' => '物流',
];

const PAYMENT_METHOD_LABELS = [
    'cash'     => '面交付現',
    'transfer' => '銀行轉帳',
    'cod'      => '貨到付款',
    'other'    => '其他（請在備註說明）',
];

const PRODUCT_STATUS_LABELS = [
    'available'  => '上架中',
    'reserved'   => '交易中',
    'sold'       => '已售出',
    'removed'    => '已下架',
    'taken_down' => '違規下架',
];

const ORDER_STATUS_LABELS = [
    'pending'   => '待確認',
    'confirmed' => '已確認',
    'completed' => '已完成',
    'cancelled' => '已取消',
];

const NOTE_STATUS_LABELS = [
    'active'     => '公開',
    'hidden'     => '檢舉審查中',
    'taken_down' => '違規下架',
    'removed'    => '已刪除',
];

const REPORT_REASON_LABELS = [
    'no_show'      => '放鳥（未依約面交）',
    'dispute'      => '交易糾紛',
    'infringement' => '盜版／侵權',
    'fake_info'    => '不實資訊',
    'harassment'   => '騷擾或不當言論',
    'other'        => '其他',
];

const REPORT_TARGET_LABELS = [
    'user'    => '使用者',
    'product' => '商品',
    'note'    => '共筆',
    'review'  => '評價',
    'order'   => '訂單',
];

const REPORT_STATUS_LABELS = [
    'open'      => '待處理',
    'resolved'  => '已處理',
    'dismissed' => '不成立',
];

const APPEAL_TYPE_LABELS = [
    'block'    => '帳號封鎖申訴',
    'takedown' => '內容下架申訴',
    'report'   => '檢舉處理結果申訴',
];

const APPEAL_STATUS_LABELS = [
    'pending'  => '待處理',
    'approved' => '申訴成立',
    'rejected' => '申訴駁回',
];

const USER_STATUS_LABELS = [
    'active'  => '正常',
    'blocked' => '已封鎖',
];

function label(array $map, ?string $key): string
{
    return $key !== null && isset($map[$key]) ? $map[$key] : (string)$key;
}
