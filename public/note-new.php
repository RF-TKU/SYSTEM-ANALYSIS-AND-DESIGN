<?php
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/notes.php';

// 分享共筆（需登入）：外部連結＋文字說明，必須勾選著作權聲明
$user = require_login();
$errors = [];
$data = ['title' => '', 'course_name' => '', 'professor' => '', 'school' => (string)$user['school'], 'description' => '', 'external_url' => ''];

if (is_post()) {
    [$data, $errors] = note_validate_input();
    if (!$errors) {
        $id = note_create((int)$user['id'], $data);
        flash('success', '共筆已分享');
        redirect('note.php?id=' . $id);
    }
}

render_header('分享共筆', ['css' => ['notes.css'], 'js' => ['notes.js'], 'narrow' => true]);
?>
<section class="card">
  <h1>分享共筆</h1>
  <?= error_summary($errors) ?>
  <form method="post" action="<?= e(url('note-new.php')) ?>" class="note-form">
    <?= csrf_field() ?>
    <?php note_render_form_fields($data, $errors, is_post() && ($_POST['agree'] ?? '') === '1'); ?>
    <div class="actions">
      <button type="submit" class="btn btn-primary">分享共筆</button>
      <a class="btn" href="<?= e(url('notes.php')) ?>">取消</a>
    </div>
  </form>
</section>
<?php render_footer(); ?>
