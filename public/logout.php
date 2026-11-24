<?php
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';

// 只接受 POST（含 CSRF token），避免被其他網站用連結強制登出
if (!is_post()) {
    abort(405);
}
logout_user();
flash('success', '您已登出');
redirect('login.php');
