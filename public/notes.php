<?php
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/notes.php';

// 共筆列表（公開）：搜尋（關鍵字、課程、教授、學校）＋分頁；登入者多一個「我的共筆」分頁
$user = current_user();
$tab = input('tab') === 'mine' ? 'mine' : 'all';
if ($tab === 'mine' && $user === null) {
    $user = require_login();
}

$filters = [
    'q'         => mb_substr(input('q'), 0, 100),
    'course'    => mb_substr(input('course'), 0, NOTE_COURSE_MAX),
    'professor' => mb_substr(input('professor'), 0, NOTE_PROFESSOR_MAX),
    'school'    => mb_substr(input('school'), 0, NOTE_SCHOOL_MAX),
];
$hasFilter = implode('', $filters) !== '';
$mineCount = $user ? (int)db_value("SELECT COUNT(*) FROM notes WHERE user_id = ? AND status <> 'removed'", [(int)$user['id']]) : 0;

$items = [];
$mine = [];
$total = 0;
[$page, $perPage, $offset] = pagination(NOTES_PER_PAGE);
if ($tab === 'mine') {
    $mine = notes_of_user((int)$user['id']);
} else {
    $total = note_search_count($filters);
    $items = note_search($filters, $perPage, $offset);
}

render_header($tab === 'mine' ? '我的共筆' : '共筆分享', ['css' => ['notes.css'], 'js' => ['notes.js']]);
?>
<section class="page-head">
  <h1>共筆分享</h1>
  <a class="btn btn-primary" href="<?= e(url('note-new.php')) ?>">＋ 分享共筆</a>
</section>

<div class="alert alert-info notes-notice" role="note">
  <strong>V1.0 不開放檔案上傳，請分享外部連結</strong>（例如雲端硬碟、HackMD 的分享連結）並附上文字說明。
  共筆以免費分享為主；發現侵權內容請使用「檢舉」，檢舉後共筆會先自動隱藏，待管理員審查。
</div>

<?php if ($user): ?>
<nav class="note-tabs" aria-label="共筆分頁">
  <a href="<?= e(url('notes.php')) ?>"<?= $tab === 'all' ? ' class="active" aria-current="page"' : '' ?>>全部共筆</a>
  <a href="<?= e(url('notes.php?tab=mine')) ?>"<?= $tab === 'mine' ? ' class="active" aria-current="page"' : '' ?>>我的共筆<span class="note-tab-count"><?= $mineCount ?></span></a>
</nav>
<?php endif; ?>

<?php if ($tab === 'all'): ?>
<section class="card note-search">
  <form method="get" action="<?= e(url('notes.php')) ?>" role="search">
    <div class="form-group">
      <label for="q">關鍵字</label>
      <div class="search-bar">
        <input type="search" id="q" name="q" value="<?= e($filters['q']) ?>" placeholder="標題、說明、課程、教授或學校" maxlength="100">
        <button type="submit" class="btn btn-primary">搜尋</button>
      </div>
    </div>
    <div class="form-row form-row-3">
      <div class="form-group">
        <label for="course">課程</label>
        <input type="text" id="course" name="course" value="<?= e($filters['course']) ?>" maxlength="<?= NOTE_COURSE_MAX ?>" placeholder="例如：微積分">
      </div>
      <div class="form-group">
        <label for="professor">教授</label>
        <input type="text" id="professor" name="professor" value="<?= e($filters['professor']) ?>" maxlength="<?= NOTE_PROFESSOR_MAX ?>" placeholder="例如：王教授">
      </div>
      <div class="form-group">
        <label for="school">學校</label>
        <input type="text" id="school" name="school" value="<?= e($filters['school']) ?>" maxlength="<?= NOTE_SCHOOL_MAX ?>">
      </div>
    </div>
    <?php if ($hasFilter): ?><p class="small"><a href="<?= e(url('notes.php')) ?>">清除搜尋條件</a></p><?php endif; ?>
  </form>
</section>

<p class="muted small note-result-count">
  <?= $hasFilter ? '符合條件的共筆' : '公開共筆' ?>共 <?= $total ?> 筆
</p>

<?php if (!$items): ?>
  <p class="empty"><?= $hasFilter ? '找不到符合條件的共筆，換個關鍵字試試看。' : '目前還沒有公開的共筆，歡迎分享第一份！' ?></p>
<?php else: ?>
  <ul class="note-list">
    <?php foreach ($items as $n): ?>
      <li class="note-card">
        <h2 class="note-card-title"><a href="<?= e(url('note.php?id=' . (int)$n['id'])) ?>"><?= e($n['title']) ?></a></h2>
        <p class="meta">
          <?php if ($n['course_name'] !== ''): ?><span><?= e($n['course_name']) ?></span><?php endif; ?>
          <?php if ($n['professor'] !== ''): ?><span><?= e($n['professor']) ?></span><?php endif; ?>
          <?php if ($n['school'] !== ''): ?><span><?= e($n['school']) ?></span><?php endif; ?>
        </p>
        <?php if (($n['description'] ?? '') !== ''): ?>
          <p class="note-card-desc"><?= e(str_limit(preg_replace('/\s+/u', ' ', (string)$n['description']), 90)) ?></p>
        <?php endif; ?>
        <p class="meta small">
          <span>分享者 <?= e($n['author_nickname']) ?></span>
          <span><time datetime="<?= e($n['created_at']) ?>"><?= e(format_datetime($n['created_at'])) ?></time></span>
        </p>
      </li>
    <?php endforeach; ?>
  </ul>
  <?= pagination_links($page, $perPage, $total, array_filter($filters, fn($v) => $v !== '')) ?>
<?php endif; ?>

<?php else: /* 我的共筆 */ ?>
<?php if (!$mine): ?>
  <p class="empty">您還沒有分享過共筆。<a href="<?= e(url('note-new.php')) ?>">分享第一份共筆</a></p>
<?php else: ?>
  <ul class="note-list">
    <?php foreach ($mine as $n): ?>
      <li class="note-card note-status-<?= e($n['status']) ?>">
        <div class="note-card-head">
          <h2 class="note-card-title"><a href="<?= e(url('note.php?id=' . (int)$n['id'])) ?>"><?= e($n['title']) ?></a></h2>
          <?= note_status_tag($n['status']) ?>
        </div>
        <p class="meta">
          <?php if ($n['course_name'] !== ''): ?><span><?= e($n['course_name']) ?></span><?php endif; ?>
          <?php if ($n['professor'] !== ''): ?><span><?= e($n['professor']) ?></span><?php endif; ?>
          <span>更新於 <?= e(format_datetime($n['updated_at'])) ?></span>
        </p>
        <?php if ($n['status'] === 'hidden'): ?>
          <p class="note-state-msg small">此共筆被檢舉，已暫時隱藏，管理員審查後會以站內通知告知結果；審查期間無法編輯或刪除。</p>
        <?php elseif ($n['status'] === 'taken_down'): ?>
          <p class="note-state-msg small">此共筆經管理員確認違規，已下架。如有疑問可以提出申訴。</p>
        <?php endif; ?>
        <div class="actions">
          <a class="btn btn-sm" href="<?= e(url('note.php?id=' . (int)$n['id'])) ?>">檢視</a>
          <?php if ($n['status'] === 'active'): ?>
            <a class="btn btn-sm btn-secondary" href="<?= e(url('note-edit.php?id=' . (int)$n['id'])) ?>">編輯</a>
          <?php elseif ($n['status'] === 'taken_down'): ?>
            <a class="btn btn-sm btn-outline-danger" href="<?= e(url('appeal.php?type=takedown&related_id=' . (int)$n['id'])) ?>">提出下架申訴</a>
          <?php endif; ?>
        </div>
      </li>
    <?php endforeach; ?>
  </ul>
<?php endif; ?>
<?php endif; ?>
<?php render_footer(); ?>
