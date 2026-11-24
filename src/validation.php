<?php
declare(strict_types=1);

function normalize_email(string $email): string
{
    return strtolower(trim($email));
}

/**
 * 只接受 .edu.tw 學校信箱（部署決策 #4）。
 * 取 @ 後面的網域轉小寫，必須「以 .edu.tw 結尾」——不能用「包含 edu.tw」判斷：
 *   允許 xxx@fy.edu.tw、xxx@mail.fy.edu.tw
 *   拒絕 xxx@edu.tw.evil.com、xxx@fakeedu.tw、xxx@edu.tw
 */
function is_edu_tw_email(string $email): bool
{
    $email = normalize_email($email);
    if (strlen($email) > 191 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
        return false;
    }
    $at = strrpos($email, '@');
    if ($at === false) {
        return false;
    }
    $domain = substr($email, $at + 1);
    $suffix = strtolower(env('ALLOWED_EMAIL_SUFFIX', '.edu.tw') ?? '.edu.tw');
    if (!str_ends_with($domain, $suffix) || strlen($domain) <= strlen($suffix)) {
        return false;
    }
    // 每一段網域標籤都必須是合法的主機名稱字元
    foreach (explode('.', $domain) as $labelPart) {
        if ($labelPart === '' || !preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/', $labelPart)) {
            return false;
        }
    }
    return true;
}

/** 密碼規則：至少 8 碼，且同時包含英文字母與數字；回傳錯誤訊息或 null */
function password_problem(string $password): ?string
{
    if (strlen($password) < 8) {
        return '密碼至少需要 8 個字元';
    }
    if (strlen($password) > 72) {
        return '密碼不可超過 72 個字元';
    }
    if (!preg_match('/[A-Za-z]/', $password) || !preg_match('/\d/', $password)) {
        return '密碼需同時包含英文字母與數字';
    }
    return null;
}

/**
 * ISBN 正規化：接受 ISBN-10 或 ISBN-13（可含連字號、空白），
 * 檢查碼正確時回傳 13 碼字串，否則回傳 null。
 */
function normalize_isbn(string $raw): ?string
{
    $s = strtoupper(preg_replace('/[\s\-]/', '', $raw) ?? '');
    if (preg_match('/^\d{9}[\dX]$/', $s)) {
        $sum = 0;
        for ($i = 0; $i < 10; $i++) {
            $d = $s[$i] === 'X' ? 10 : (int)$s[$i];
            if ($s[$i] === 'X' && $i !== 9) {
                return null;
            }
            $sum += $d * (10 - $i);
        }
        if ($sum % 11 !== 0) {
            return null;
        }
        $core = '978' . substr($s, 0, 9);
        return $core . isbn13_check_digit($core);
    }
    if (preg_match('/^(978|979)\d{10}$/', $s)) {
        return isbn13_check_digit(substr($s, 0, 12)) === $s[12] ? $s : null;
    }
    return null;
}

function isbn13_check_digit(string $first12): string
{
    $sum = 0;
    for ($i = 0; $i < 12; $i++) {
        $sum += (int)$first12[$i] * ($i % 2 === 0 ? 1 : 3);
    }
    return (string)((10 - $sum % 10) % 10);
}

/** ISBN-13（978 開頭）轉 ISBN-10；無法轉換時回傳 null */
function isbn13_to_10(string $isbn13): ?string
{
    if (!preg_match('/^978\d{10}$/', $isbn13)) {
        return null;
    }
    $core = substr($isbn13, 3, 9);
    $sum = 0;
    for ($i = 0; $i < 9; $i++) {
        $sum += (int)$core[$i] * (10 - $i);
    }
    $check = (11 - $sum % 11) % 11;
    return $core . ($check === 10 ? 'X' : (string)$check);
}

/** 只允許 http/https 外部連結（共筆連結等） */
function is_valid_http_url(string $url): bool
{
    if (strlen($url) > 500 || filter_var($url, FILTER_VALIDATE_URL) === false) {
        return false;
    }
    $scheme = strtolower((string)parse_url($url, PHP_URL_SCHEME));
    $host = (string)parse_url($url, PHP_URL_HOST);
    return in_array($scheme, ['http', 'https'], true) && $host !== '';
}

/** 字串長度檢查（多位元組），回傳錯誤訊息或 null */
function length_problem(string $value, string $field, int $min, int $max): ?string
{
    $len = mb_strlen($value);
    if ($len < $min) {
        return $min === 1 ? "請填寫{$field}" : "{$field}至少需要 {$min} 個字";
    }
    if ($len > $max) {
        return "{$field}不可超過 {$max} 個字";
    }
    return null;
}

/** 價格檢查：必須是 1–100000 的整數；回傳整數或 null */
function parse_price(string $raw): ?int
{
    $raw = trim($raw);
    if (!preg_match('/^\d{1,6}$/', $raw)) {
        return null; // 負數、小數、文字一律拒絕
    }
    $v = (int)$raw;
    return ($v >= 1 && $v <= 100000) ? $v : null;
}
