<?php
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/notes.php';

// 編輯／刪除共筆：只有作者；只有「公開」狀態可以編輯或刪除（檢舉審查中、違規下架期間鎖定）
$user = require_login();
$id = input_int('id');
$note = $id ? note_find($id) : null;
if ($note === null || $note['status'] === 'removed') {
    abort(404);
}
if ((int)$note['user_id'] !== (int)$user['id']) {
    abort(403);
}
$locked = !note_can_modify($note, $user);
$errors = [];
$data = $note;

if (is_post()) {
    if ($locked) {
        abort(403, '此共筆目前為「' . label(NOTE_STATUS_LABELS, $note['status']) . '」狀態，無法編輯或刪除');
    }
    if (input('action') === 'delete') {
        note_remove((int)$note['id'], (int)$user['id']);
        flash('success', '共筆已刪除');
        redirect('notes.php?tab=mine');
    }
    [$data, $errors] = note_validate_input();
    if (!$errors) {
        note_update((int)$note['id'], (int)$user['id'], $data);
        flash('success', '共筆已更新');
        redirect('note.php?id=' . (int)$note['id']);
    }
}

render_header('編輯共筆', ['css' => ['notes.css'], 'js' => ['notes.js'], 'narrow' => true]);
?>
<p class="small"><a href="<?= e(url('note.php?id=' . (int)$note['id'])) ?>">← 回共筆頁面</a></p>
<section class="card">
  <h1>編輯共筆</h1>
  <?php if ($locked): ?>
    <div class="alert alert-warning" role="status">
      此共筆目前為 <?= note_status_tag($note['status']) ?> 狀態，無法編輯或刪除。
      <?php if ($note['status'] === 'hidden'): ?>
        共筆被檢舉後會暫時隱藏，待管理員審查，結果會以站內通知告知。
      <?php elseif ($note['status'] === 'taken_down'): ?>
        經管理員確認違規已下架，如有疑問可以 <a href="<?= e(url('appeal.php?type=takedown&related_id=' . (int)$note['id'])) ?>">提出下架申訴</a>。
      <?php endif; ?>
    </div>
  <?php else: ?>
    <?= error_summary($errors) ?>
    <form method="post" action="<?= e(url('note-edit.php?id=' . (int)$note['id'])) ?>" class="note-form">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="update">
      <?php note_render_form_fields($data, $errors, is_post() && ($_POST['agree'] ?? '') === '1'); ?>
      <div class="actions">
        <button type="submit" class="btn btn-primary">儲存變更</button>
        <a class="btn" href="<?= e(url('note.php?id=' . (int)$note['id'])) ?>">取消</a>
      </div>
    </form>
  <?php endif; ?>
</section>

<?php if (!$locked): ?>
<section class="card note-danger-zone">
  <h2>刪除共筆</h2>
  <p class="small muted">刪除後共筆不再公開，也不會出現在「我的共筆」。</p>
  <form method="post" action="<?= e(url('note-edit.php?id=' . (int)$note['id'])) ?>" data-confirm="確定要刪除這份共筆嗎？刪除後無法復原。">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="delete">
    <button type="submit" class="btn btn-outline-danger">刪除這份共筆</button>
  </form>
</section>
<?php endif; ?>
<?php render_footer(); ?>
