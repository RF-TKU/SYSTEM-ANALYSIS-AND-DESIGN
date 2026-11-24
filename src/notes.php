<?php
declare(strict_types=1);

/**
 * 共筆分享（notes-price 模組）。
 * - V1.0 不開放檔案上傳，只分享「外部連結＋文字說明」（部署決策 #6、待決 #3）
 * - 公開列表只顯示 notes.status = 'active' 且作者 users.status = 'active'
 * - 被檢舉時 report.php（admin 模組）會把 status 改成 hidden；管理員審查後改回 active 或 taken_down
 * - 作者刪除 → removed（保留資料列供稽核）
 */

const NOTE_TITLE_MAX = 150;
const NOTE_COURSE_MAX = 100;
const NOTE_PROFESSOR_MAX = 50;
const NOTE_SCHOOL_MAX = 100;
const NOTE_DESCRIPTION_MAX = 2000;
const NOTES_PER_PAGE = 12;

/** 狀態標籤的 CSS class */
const NOTE_STATUS_TAGS = [
    'active'     => 'tag-green',
    'hidden'     => 'tag-orange',
    'taken_down' => 'tag-red',
    'removed'    => 'tag-gray',
];

/** 取一筆共筆（含作者暱稱與狀態），查無回傳 null */
function note_find(int $id): ?array
{
    return db_one(
        'SELECT n.*, u.nickname AS author_nickname, u.status AS author_status
           FROM notes n JOIN users u ON u.id = n.user_id
          WHERE n.id = ?',
        [$id]
    );
}

/** 是否為公開可見（共筆 active 且作者正常） */
function note_is_public(array $note): bool
{
    return $note['status'] === 'active' && ($note['author_status'] ?? 'active') === 'active';
}

/**
 * 誰可以看共筆詳細頁：
 *   公開共筆 → 所有人；管理員 → 全部（含已刪除，供審查）；作者 → 自己未刪除的共筆（含檢舉審查中／違規下架）
 */
function note_can_view(array $note, ?array $user): bool
{
    if (note_is_public($note)) {
        return true;
    }
    if ($user === null) {
        return false;
    }
    if ($user['role'] === 'admin') {
        return true;
    }
    return (int)$note['user_id'] === (int)$user['id'] && $note['status'] !== 'removed';
}

/** 作者只能在「公開」狀態下編輯或刪除；檢舉審查中與違規下架期間鎖定 */
function note_can_modify(array $note, ?array $user): bool
{
    return $user !== null && (int)$note['user_id'] === (int)$user['id'] && $note['status'] === 'active';
}

/**
 * 從 POST 讀取並驗證共筆表單。
 * @return array{0: array, 1: array<string,string>}  [$data, $errors]
 */
function note_validate_input(): array
{
    $data = [
        'title'        => note_clean_line(input('title')),
        'course_name'  => note_clean_line(input('course_name')),
        'professor'    => note_clean_line(input('professor')),
        'school'       => note_clean_line(input('school')),
        'description'  => note_clean_text((string)($_POST['description'] ?? '')),
        'external_url' => trim(input('external_url')),
    ];
    $errors = [];
    foreach ([
        'title'       => ['標題', 1, NOTE_TITLE_MAX],
        'course_name' => ['課程名稱', 1, NOTE_COURSE_MAX],
        'professor'   => ['授課教授', 0, NOTE_PROFESSOR_MAX],
        'school'      => ['學校', 0, NOTE_SCHOOL_MAX],
        'description' => ['說明', 0, NOTE_DESCRIPTION_MAX],
    ] as $field => [$label, $min, $max]) {
        if ($problem = length_problem($data[$field], $label, $min, $max)) {
            $errors[$field] = $problem;
        }
    }
    $url = $data['external_url'];
    if ($url === '') {
        $errors['external_url'] = '請填寫外部連結（例如雲端硬碟分享連結）';
    } elseif (!is_valid_http_url($url) || preg_match('/[\s<>"\'`]/u', $url)) {
        $errors['external_url'] = '外部連結只接受 http:// 或 https:// 開頭的完整網址（不接受 javascript:、data:、ftp: 等連結），長度不可超過 500 字';
    }
    if (($_POST['agree'] ?? '') !== '1') {
        $errors['agree'] = '請勾選「我有權分享此內容，未侵害他人著作權」';
    }
    return [$data, $errors];
}

/** 單行文字：去除控制字元、壓縮換行 */
function note_clean_line(string $s): string
{
    return trim((string)preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $s));
}

/** 多行文字：統一換行符號、去除其他控制字元 */
function note_clean_text(string $s): string
{
    $s = str_replace(["\r\n", "\r"], "\n", $s);
    return trim((string)preg_replace('/[\x00-\x08\x0B-\x1F\x7F]/u', '', $s));
}

function note_create(int $userId, array $data): int
{
    return db_insert(
        'INSERT INTO notes (user_id, title, course_name, professor, school, description, external_url, status)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
        [$userId, $data['title'], $data['course_name'], $data['professor'], $data['school'],
         $data['description'] !== '' ? $data['description'] : null, $data['external_url'], 'active']
    );
}

/** 更新共筆內容（只在 active 狀態下生效，避免審查期間被改掉證據） */
function note_update(int $id, int $userId, array $data): void
{
    db_exec(
        "UPDATE notes SET title = ?, course_name = ?, professor = ?, school = ?, description = ?, external_url = ?
          WHERE id = ? AND user_id = ? AND status = 'active'",
        [$data['title'], $data['course_name'], $data['professor'], $data['school'],
         $data['description'] !== '' ? $data['description'] : null, $data['external_url'], $id, $userId]
    );
}

/** 作者自行刪除 → removed */
function note_remove(int $id, int $userId): bool
{
    return db_exec("UPDATE notes SET status = 'removed' WHERE id = ? AND user_id = ? AND status = 'active'", [$id, $userId]) > 0;
}

/**
 * 公開列表的搜尋條件（WHERE 片段全部是固定字串，使用者輸入只放在參數裡）。
 * @return array{0: string, 1: array}
 */
function note_search_where(array $f): array
{
    $where = ["n.status = 'active'", "u.status = 'active'"];
    $params = [];
    if (($f['q'] ?? '') !== '') {
        $like = '%' . note_like_escape($f['q']) . '%';
        $where[] = '(n.title LIKE ? OR n.description LIKE ? OR n.course_name LIKE ? OR n.professor LIKE ? OR n.school LIKE ?)';
        array_push($params, $like, $like, $like, $like, $like);
    }
    foreach (['course' => 'n.course_name', 'professor' => 'n.professor', 'school' => 'n.school'] as $key => $column) {
        if (($f[$key] ?? '') !== '') {
            // $column 來自上面的固定白名單
            $where[] = $column . ' LIKE ?';
            $params[] = '%' . note_like_escape($f[$key]) . '%';
        }
    }
    return [implode(' AND ', $where), $params];
}

function note_search_count(array $filters): int
{
    [$where, $params] = note_search_where($filters);
    return (int)db_value('SELECT COUNT(*) FROM notes n JOIN users u ON u.id = n.user_id WHERE ' . $where, $params);
}

function note_search(array $filters, int $limit, int $offset): array
{
    [$where, $params] = note_search_where($filters);
    $params[] = $limit;
    $params[] = $offset;
    return db_all(
        'SELECT n.id, n.user_id, n.title, n.course_name, n.professor, n.school, n.description, n.created_at,
                u.nickname AS author_nickname
           FROM notes n JOIN users u ON u.id = n.user_id
          WHERE ' . $where . '
          ORDER BY n.created_at DESC, n.id DESC
          LIMIT ? OFFSET ?',
        $params
    );
}

/** 「我的共筆」：作者自己的所有共筆（不含已自行刪除者） */
function notes_of_user(int $userId): array
{
    return db_all(
        "SELECT * FROM notes WHERE user_id = ? AND status <> 'removed' ORDER BY created_at DESC, id DESC",
        [$userId]
    );
}

/** LIKE 萬用字元跳脫（MySQL 預設跳脫字元為反斜線） */
function note_like_escape(string $s): string
{
    return addcslashes($s, '\\%_');
}

/** 狀態標籤 HTML */
function note_status_tag(string $status): string
{
    return '<span class="tag ' . e(NOTE_STATUS_TAGS[$status] ?? 'tag-gray') . '">' . e(label(NOTE_STATUS_LABELS, $status)) . '</span>';
}

/** 外部連結的網域（顯示用） */
function note_url_host(string $url): string
{
    return (string)parse_url($url, PHP_URL_HOST);
}

/** 新增／編輯共筆共用的表單欄位（呼叫端負責 <form>、csrf_field() 與送出按鈕） */
function note_render_form_fields(array $data, array $errors, bool $agreed = false): void
{
    ?>
    <div class="alert alert-info small" role="note">
      V1.0 不開放檔案上傳，請貼上<strong>外部連結</strong>（例如 Google 雲端硬碟、HackMD 的「知道連結的人可檢視」分享網址），並用文字說明內容。
    </div>
    <div class="form-group">
      <label for="title">標題 <span class="req">*</span></label>
      <input type="text" id="title" name="title" value="<?= e($data['title'] ?? '') ?>" maxlength="<?= NOTE_TITLE_MAX ?>" required placeholder="例如：微積分期中考重點整理">
      <?= field_error($errors, 'title') ?>
    </div>
    <div class="form-row form-row-3">
      <div class="form-group">
        <label for="course_name">課程名稱 <span class="req">*</span></label>
        <input type="text" id="course_name" name="course_name" value="<?= e($data['course_name'] ?? '') ?>" maxlength="<?= NOTE_COURSE_MAX ?>" required>
        <?= field_error($errors, 'course_name') ?>
      </div>
      <div class="form-group">
        <label for="professor">授課教授</label>
        <input type="text" id="professor" name="professor" value="<?= e($data['professor'] ?? '') ?>" maxlength="<?= NOTE_PROFESSOR_MAX ?>" placeholder="例如：王教授">
        <?= field_error($errors, 'professor') ?>
      </div>
      <div class="form-group">
        <label for="school">學校</label>
        <input type="text" id="school" name="school" value="<?= e($data['school'] ?? '') ?>" maxlength="<?= NOTE_SCHOOL_MAX ?>">
        <?= field_error($errors, 'school') ?>
      </div>
    </div>
    <div class="form-group">
      <label for="external_url">外部連結 <span class="req">*</span></label>
      <input type="url" id="external_url" name="external_url" value="<?= e($data['external_url'] ?? '') ?>" maxlength="500" required placeholder="https://drive.google.com/…" inputmode="url" data-note-url>
      <p class="hint">只接受 http:// 或 https:// 開頭的網址。請確認連結權限為「知道連結的人可檢視」，且不含個人資料。</p>
      <p class="field-error note-url-client-error" hidden>外部連結只接受 http:// 或 https:// 開頭的網址</p>
      <?= field_error($errors, 'external_url') ?>
    </div>
    <div class="form-group">
      <label for="description">說明</label>
      <textarea id="description" name="description" rows="6" maxlength="<?= NOTE_DESCRIPTION_MAX ?>" data-counter="description-counter" placeholder="內容範圍、適用的學期或版本、整理方式…"><?= e($data['description'] ?? '') ?></textarea>
      <p class="hint"><span id="description-counter">0</span> / <?= NOTE_DESCRIPTION_MAX ?> 字</p>
      <?= field_error($errors, 'description') ?>
    </div>
    <div class="form-group note-agree">
      <label class="checkbox">
        <input type="checkbox" name="agree" value="1"<?= $agreed ? ' checked' : '' ?> required>
        <span>我有權分享此內容，未侵害他人著作權（不得分享盜版講義、掃描書或未經授權的教材）。違規內容經檢舉會被下架，屢犯者列入黑名單。</span>
      </label>
      <?= field_error($errors, 'agree') ?>
    </div>
    <?php
}
