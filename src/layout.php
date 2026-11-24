<?php
declare(strict_types=1);

/**
 * 版面：render_header($title, $opts) … 頁面內容 … render_footer($opts)
 * $opts:
 *   'css' => ['listings.css']   額外載入 public/assets/css/ 下的檔案
 *   'js'  => ['listings.js']    額外載入 public/assets/js/ 下的檔案（CSP 禁止 inline script，JS 一律放外部檔）
 *   'narrow' => true            窄版內容（表單頁）
 */
function render_header(string $title, array $opts = []): void
{
    $user = current_user();
    $unread = $user ? unread_notification_count((int)$user['id']) : 0;
    $current = basename($_SERVER['SCRIPT_NAME'] ?? '');
    $navLink = function (string $href, string $text, string $extra = '') use ($current): string {
        $active = basename(parse_url($href, PHP_URL_PATH) ?: '') === $current ? ' aria-current="page" class="active"' : '';
        return '<a href="' . e(url($href)) . '"' . $active . '>' . e($text) . $extra . '</a>';
    };
    $GLOBALS['_layout_opts'] = $opts;
    ?>
<!DOCTYPE html>
<html lang="zh-Hant-TW">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf-token" content="<?= e(csrf_token()) ?>">
<title><?= e($title) ?>｜二手教科書與共筆媒合</title>
<link rel="stylesheet" href="<?= e(asset('css/app.css')) ?>">
<?php foreach ($opts['css'] ?? [] as $css): ?>
<link rel="stylesheet" href="<?= e(asset('css/' . $css)) ?>">
<?php endforeach; ?>
</head>
<body>
<header class="site-header">
  <div class="container header-inner">
    <a class="brand" href="<?= e(url('index.php')) ?>"><span class="brand-mark" aria-hidden="true">書</span><span class="brand-text">二手書媒合</span></a>
    <div class="nav-menu">
      <input type="checkbox" id="nav-toggle" class="nav-toggle-input">
      <label for="nav-toggle" class="nav-toggle" aria-label="開啟選單">
        <span class="hamburger" aria-hidden="true"></span>
        <?php if ($unread > 0): ?><span class="badge badge-dot"><?= $unread ?></span><?php endif; ?>
      </label>
      <nav class="main-nav" aria-label="主選單">
        <?= $navLink('search.php', '找書') ?>
        <?= $navLink('notes.php', '共筆') ?>
        <?php if ($user): ?>
          <?= $navLink('sell.php', '我要賣書') ?>
          <?= $navLink('my-listings.php', '我的上架') ?>
          <?= $navLink('wishlist.php', '願望清單') ?>
          <?= $navLink('orders.php', '我的訂單') ?>
          <?= $navLink('notifications.php', '通知', $unread > 0 ? ' <span class="badge">' . $unread . '</span>' : '') ?>
          <?= $navLink('profile.php', '我的帳號') ?>
          <?php if ($user['role'] === 'admin'): ?><?= $navLink('admin/index.php', '管理後台') ?><?php endif; ?>
          <form method="post" action="<?= e(url('logout.php')) ?>" class="nav-logout">
            <?= csrf_field() ?>
            <button type="submit" class="link-button">登出</button>
          </form>
        <?php else: ?>
          <?= $navLink('login.php', '登入') ?>
          <?= $navLink('register.php', '註冊') ?>
        <?php endif; ?>
      </nav>
    </div>
  </div>
</header>
<main class="container<?= !empty($opts['narrow']) ? ' narrow' : '' ?>" id="main">
<?php foreach (take_flashes() as $f): ?>
  <div class="alert alert-<?= e($f['type']) ?>" role="<?= $f['type'] === 'error' ? 'alert' : 'status' ?>"><?= e($f['message']) ?></div>
<?php endforeach; ?>
<?php
}

function render_footer(): void
{
    $opts = $GLOBALS['_layout_opts'] ?? [];
    ?>
</main>
<footer class="site-footer">
  <div class="container">
    <p>二手教科書與共筆智慧媒合系統 V1.0 ・ 第六組 ・ 平台不經手金流，交易款項由買賣雙方自行約定</p>
    <p><a href="<?= e(url('terms.php')) ?>">使用規範與上架聲明</a> ・ 禁止上架盜版影印書與侵權共筆，發現請使用檢舉功能</p>
  </div>
</footer>
<script src="<?= e(asset('js/app.js')) ?>"></script>
<?php foreach ($opts['js'] ?? [] as $js): ?>
<script src="<?= e(asset('js/' . $js)) ?>"></script>
<?php endforeach; ?>
</body>
</html>
<?php
}

/** 表單欄位錯誤訊息 */
function field_error(array $errors, string $field): string
{
    return isset($errors[$field]) ? '<p class="field-error">' . e($errors[$field]) . '</p>' : '';
}

/** 錯誤總覽 */
function error_summary(array $errors): string
{
    if (!$errors) {
        return '';
    }
    $html = '<div class="alert alert-error" role="alert"><strong>請修正以下問題：</strong><ul>';
    foreach ($errors as $msg) {
        $html .= '<li>' . e($msg) . '</li>';
    }
    return $html . '</ul></div>';
}

/** 星等顯示（1–5） */
function stars(float|int|null $rating): string
{
    if ($rating === null) {
        return '<span class="muted">尚無評價</span>';
    }
    $full = (int)round((float)$rating);
    return '<span class="stars" aria-label="' . e(number_format((float)$rating, 1)) . ' 顆星">'
        . str_repeat('★', $full) . '<span class="stars-empty">' . str_repeat('★', 5 - $full) . '</span></span>';
}

/** 封面圖（無封面時顯示文字佔位） */
function cover_img(?string $url, string $title, string $class = 'cover'): string
{
    if ($url && preg_match('~^https?://~i', $url)) {
        return '<img class="' . e($class) . '" src="' . e($url) . '" alt="' . e($title) . ' 封面" loading="lazy" referrerpolicy="no-referrer">';
    }
    return '<div class="' . e($class) . ' cover-placeholder" aria-hidden="true">' . e(mb_substr($title, 0, 8)) . '</div>';
}
