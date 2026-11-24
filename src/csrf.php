<?php
declare(strict_types=1);

/**
 * CSRF 防護：bootstrap.php 會對「所有」POST 請求自動呼叫 csrf_verify()，
 * 所以每個 POST 表單都必須放 <?= csrf_field() ?>；AJAX 請改帶 X-CSRF-Token 標頭。
 */
function csrf_token(): string
{
    if (empty($_SESSION['_csrf'])) {
        $_SESSION['_csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['_csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="_csrf" value="' . e(csrf_token()) . '">';
}

function csrf_verify(): void
{
    $sent = $_POST['_csrf'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    $expected = $_SESSION['_csrf'] ?? '';
    if (!is_string($sent) || $expected === '' || !hash_equals($expected, $sent)) {
        app_log('warning', 'CSRF token mismatch', ['uri' => $_SERVER['REQUEST_URI'] ?? '', 'ip' => client_ip()]);
        abort(419);
    }
}
