<?php
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/notes.php';

// 共筆詳細頁：非公開（檢舉審查中、違規下架、作者被封鎖）的共筆對一般人一律 404；作者本人與管理員可看並顯示狀態
$user = current_user();
$id = input_int('id');
$note = $id ? note_find($id) : null;
if ($note === null || !note_can_view($note, $user)) {
    abort(404);
}

$isAuthor = $user !== null && (int)$note['user_id'] === (int)$user['id'];
$isAdminView = !$isAuthor && $user !== null && $user['role'] === 'admin';
$urlOk = is_valid_http_url((string)$note['external_url']);

render_header($note['title'], ['css' => ['notes.css'], 'js' => ['notes.js']]);
?>
<p class="small"><a href="<?= e(url($isAuthor ? 'notes.php?tab=mine' : 'notes.php')) ?>">← 回共筆列表</a></p>

<?php if (!note_is_public($note)): ?>
  <div class="alert alert-warning" role="status">
    <strong>此共筆目前不公開：</strong><?= note_status_tag($note['status']) ?>
    <?php if ($note['status'] === 'active' && $note['author_status'] !== 'active'): ?>
      作者帳號已被封鎖，共筆不對外顯示。
    <?php elseif ($note['status'] === 'hidden'): ?>
      共筆被檢舉，已暫時隱藏，待管理員審查。<?= $isAuthor ? '審查期間無法編輯或刪除，結果會以站內通知告知。' : '' ?>
    <?php elseif ($note['status'] === 'taken_down'): ?>
      經管理員確認違規，已下架。
      <?php if ($isAuthor): ?><a href="<?= e(url('appeal.php?type=takedown&related_id=' . (int)$note['id'])) ?>">提出下架申訴</a><?php endif; ?>
    <?php elseif ($note['status'] === 'removed'): ?>
      作者已自行刪除。
    <?php endif; ?>
    <?php if ($isAdminView): ?><span class="muted">（您以管理員身分檢視）</span><?php endif; ?>
  </div>
<?php endif; ?>

<article class="card note-detail">
  <h1 class="note-title"><?= e($note['title']) ?></h1>
  <dl class="details note-details">
    <dt>課程</dt><dd><?= $note['course_name'] !== '' ? e($note['course_name']) : '<span class="muted">未填寫</span>' ?></dd>
    <dt>教授</dt><dd><?= $note['professor'] !== '' ? e($note['professor']) : '<span class="muted">未填寫</span>' ?></dd>
    <dt>學校</dt><dd><?= $note['school'] !== '' ? e($note['school']) : '<span class="muted">未填寫</span>' ?></dd>
    <dt>分享者</dt><dd><a href="<?= e(url('user.php?id=' . (int)$note['user_id'])) ?>"><?= e($note['author_nickname']) ?></a></dd>
    <dt>分享時間</dt><dd><time datetime="<?= e($note['created_at']) ?>"><?= e(format_datetime($note['created_at'])) ?></time></dd>
  </dl>

  <section class="note-link-box" aria-labelledby="note-link-heading">
    <h2 id="note-link-heading">共筆連結</h2>
    <?php if ($urlOk): ?>
      <p>
        <a class="btn btn-primary note-external" href="<?= e($note['external_url']) ?>" target="_blank" rel="noopener noreferrer nofollow ugc">開啟共筆（<?= e(note_url_host($note['external_url'])) ?>）↗</a>
      </p>
      <p class="note-url small"><?= e($note['external_url']) ?></p>
      <p class="hint note-link-warning">外部連結，請自行判斷安全性。本站不提供檔案上傳，也不保證外部網站的內容。</p>
    <?php else: ?>
      <p class="muted">此連結格式不正確，已停止顯示。</p>
    <?php endif; ?>
  </section>

  <section class="note-description" aria-labelledby="note-desc-heading">
    <h2 id="note-desc-heading">說明</h2>
    <?php if (($note['description'] ?? '') !== ''): ?>
      <div class="note-desc-text"><?= nl2br(e($note['description']), false) ?></div>
    <?php else: ?>
      <p class="muted">分享者沒有填寫說明。</p>
    <?php endif; ?>
  </section>

  <p class="small muted note-declaration">分享者已聲明「有權分享此內容，未侵害他人著作權」。共筆以免費分享為主，禁止分享盜版講義、掃描書或其他侵權內容。</p>

  <div class="actions">
    <?php if ($isAuthor && $note['status'] === 'active'): ?>
      <a class="btn btn-secondary" href="<?= e(url('note-edit.php?id=' . (int)$note['id'])) ?>">編輯</a>
      <form method="post" action="<?= e(url('note-edit.php?id=' . (int)$note['id'])) ?>" class="inline-form" data-confirm="確定要刪除這份共筆嗎？刪除後無法復原。">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="delete">
        <button type="submit" class="btn btn-outline-danger">刪除</button>
      </form>
    <?php endif; ?>
    <?php if (!$isAuthor && note_is_public($note)): ?>
      <a class="btn btn-outline-danger btn-sm" href="<?= e(url('report.php?type=note&id=' . (int)$note['id'])) ?>">檢舉（侵權／不當內容）</a>
    <?php endif; ?>
  </div>
</article>
<?php render_footer(); ?>
